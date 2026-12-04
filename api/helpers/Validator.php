<?php
declare(strict_types=1);

final class Validator
{
    private array $errors = [];

    public function __construct(private array $data) {}

    public static function make(array $data): self { return new self($data); }

    private function val(string $f): string
    {
        $v = $this->data[$f] ?? '';
        return is_string($v) ? trim($v) : (is_scalar($v) ? (string)$v : '');
    }

    public function required(string ...$fields): self
    {
        foreach ($fields as $f) {
            if ($this->val($f) === '') $this->errors[$f] = "$f is required";
        }
        return $this;
    }

    public function email(string $f): self
    {
        if ($this->val($f) !== '' && !filter_var($this->val($f), FILTER_VALIDATE_EMAIL)) {
            $this->errors[$f] = 'Invalid email address';
        }
        return $this;
    }

    public function min(string $f, int $len): self
    {
        if ($this->val($f) !== '' && mb_strlen($this->val($f)) < $len) {
            $this->errors[$f] = "$f must be at least $len characters";
        }
        return $this;
    }

    public function max(string $f, int $len): self
    {
        if (mb_strlen($this->val($f)) > $len) $this->errors[$f] = "$f must be at most $len characters";
        return $this;
    }

    public function in(string $f, array $allowed): self
    {
        if ($this->val($f) !== '' && !in_array($this->val($f), $allowed, true)) {
            $this->errors[$f] = "$f must be one of: " . implode(', ', $allowed);
        }
        return $this;
    }

    public function integer(string $f, ?int $min = null, ?int $max = null): self
    {
        $v = $this->val($f);
        if ($v === '') return $this;
        if (!preg_match('/^-?\d+$/', $v)) { $this->errors[$f] = "$f must be an integer"; return $this; }
        if ($min !== null && (int)$v < $min) $this->errors[$f] = "$f must be >= $min";
        if ($max !== null && (int)$v > $max) $this->errors[$f] = "$f must be <= $max";
        return $this;
    }

    public function date(string $f): self
    {
        $v = $this->val($f);
        if ($v !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $v);
            if (!$d || $d->format('Y-m-d') !== $v) $this->errors[$f] = "$f must be a date (YYYY-MM-DD)";
        }
        return $this;
    }

    public function url(string $f): self
    {
        $v = $this->val($f);
        if ($v !== '' && (!preg_match('#^https?://#i', $v) || !filter_var($v, FILTER_VALIDATE_URL))) {
            $this->errors[$f] = "$f must be a valid http(s) URL";
        }
        return $this;
    }

    /** Admin password policy: >= 8 chars with upper, lower and a digit. */
    public function strongPassword(string $f): self
    {
        if ($this->val($f) !== '' && !self::isStrong($this->val($f))) {
            $this->errors[$f] = 'Password must be at least 8 characters and include upper-case, lower-case and a number';
        }
        return $this;
    }

    public static function isStrong(string $p): bool
    {
        return strlen($p) >= 8 && preg_match('/[a-z]/', $p) && preg_match('/[A-Z]/', $p) && preg_match('/\d/', $p);
    }

    public function fails(): bool { return !empty($this->errors); }

    public function errors(): array { return $this->errors; }

    /** Abort with 422 if validation failed. */
    public function validate(): void
    {
        if ($this->errors) {
            Response::error(reset($this->errors), 422, ['fields' => $this->errors]);
        }
    }

    /** Validate an uploaded resume (pdf/doc/docx, size limit from site settings, default 5MB). */
    public static function resumeFile(?array $file): void
    {
        $maxMb = max(1, (int)Settings::get('max_resume_mb', '5'));
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            Response::error('Resume file is required', 422);
        }
        if ($file['error'] !== UPLOAD_ERR_OK) Response::error('Upload failed', 400);
        if ($file['size'] > $maxMb * 1024 * 1024) Response::error("File must be {$maxMb}MB or smaller", 422);
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed = array_values(array_intersect(
            array_map('trim', explode(',', strtolower((string)Settings::get('allowed_file_types', 'pdf,doc,docx')))), ['pdf', 'doc', 'docx']
        )) ?: ['pdf', 'doc', 'docx'];
        if (!in_array($ext, $allowed, true)) {
            Response::error('Only ' . strtoupper(implode(', ', $allowed)) . ' files are allowed', 422);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $okMimes = [
            'application/pdf',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
            'application/octet-stream',
        ];
        if (!in_array($mime, $okMimes, true)) Response::error('Invalid file type', 422);
    }

    /** Validate a profile photo / company logo (jpg, png, webp; max 2MB; must be a real image). */
    public static function imageFile(?array $file): string
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) Response::error('Image file is required', 422);
        if ($file['error'] !== UPLOAD_ERR_OK) Response::error('Upload failed', 400);
        if ($file['size'] > 2 * 1024 * 1024) Response::error('Image must be 2MB or smaller', 422);
        $info = @getimagesize($file['tmp_name']);
        $map = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        if (!$info || !isset($map[$info[2]])) Response::error('Only JPG, PNG or WEBP images are allowed', 422);
        return $map[$info[2]]; // extension derived from real content, not the client file name
    }

    /** Move a validated upload into public/uploads/<sub>/ and return the relative path. */
    public static function storeUpload(array $file, string $sub, string $ext, string $prefix = ''): string
    {
        $dir = dirname(__DIR__, 2) . '/public/uploads/' . $sub;
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $name = $prefix . bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
            Response::error('Could not save file', 500);
        }
        return $sub . '/' . $name;
    }

    public static function storeResume(array $file): string
    {
        return self::storeUpload($file, 'resumes', strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)));
    }
}
