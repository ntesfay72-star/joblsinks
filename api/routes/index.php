<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
$root = dirname(__DIR__);
require_once $root . '/config/stripe.php';
require_once $root . '/middleware/AuthMiddleware.php';
require_once $root . '/middleware/AdminMiddleware.php';
foreach (['Auth', 'Job', 'Application', 'Profile', 'Payment', 'Admin', 'AdminCurrency', 'AdminSettings', 'AdminEmail', 'AdminTools', 'Notification', 'Feedback', 'Report'] as $c) {
    require_once "$root/controllers/{$c}Controller.php";
}

Response::securityHeaders();
Response::cors();

set_exception_handler(function (Throwable $e) {
    error_log((string)$e);
    OpsLog::error($e->getMessage(), $e->getFile() . ':' . $e->getLine());
    Response::error(env('APP_ENV') === 'production' ? 'Server error' : $e->getMessage(), 500);
});

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$path = preg_replace('#^.*?/api#', '', $path, 1);
$path = '/' . trim($path, '/');

/* ---- maintenance mode (Super Admin → Settings): everything except admin, settings, currencies, webhooks and unsubscribe returns 503 ---- */
try {
    if (Settings::get('maintenance_mode', '0') === '1'
        && !preg_match('#^/(admin/|settings|currencies|payments/webhook|unsubscribe|auth/me$)#', $path)) {
        header('Retry-After: 300');
        Response::error('The site is under maintenance. Please try again shortly.', 503, ['maintenance' => true]);
    }
} catch (\PDOException $e) { /* database down: let the request fail normally below */ }

/* ---- rate limiting (file-based token bucket per IP; see helpers/RateLimit.php) ---- */
if (preg_match('#^/auth/(?!me$)#', $path)) {
    RateLimit::hit('auth', (int)env('RATE_AUTH_PER_MIN', '5'));
} elseif (str_starts_with($path, '/payments/') && $path !== '/payments/webhook') {
    RateLimit::hit('pay', (int)env('RATE_PAY_PER_MIN', '5'));
} elseif (str_starts_with($path, '/admin/')) {
    RateLimit::hit('admin', (int)env('RATE_ADMIN_PER_MIN', '10'));
} elseif ($method === 'POST' && in_array($path, ['/auth/send-verification', '/auth/change-email'], true)) {
    RateLimit::hit('auth', (int)env('RATE_AUTH_PER_MIN', '5'));
} elseif ($method === 'POST' && ($path === '/feedback' || preg_match('#^/jobs/\d+/report$#', $path))) {
    RateLimit::hit('misc', 10);
}

// [method, regex, handler]
$routes = [
    // auth
    ['POST',   '#^/auth/register$#',            fn() => AuthController::register()],
    ['POST',   '#^/auth/resend-signup-verification$#', fn() => AuthController::resendSignupVerification()],
    ['POST',   '#^/auth/verify-signup-otp$#',   fn() => AuthController::verifySignupOtp()],
    ['POST',   '#^/auth/resend-signup-otp$#',   fn() => AuthController::resendSignupOtp()],
    ['POST',   '#^/auth/login$#',               fn() => AuthController::login()],
    ['GET',    '#^/auth/me$#',                  fn() => AuthController::me()],
    ['POST',   '#^/auth/forgot-password$#',     fn() => AuthController::forgotPassword()],
    ['POST',   '#^/auth/reset-password$#',      fn() => AuthController::resetPassword()],
    ['POST',   '#^/auth/send-verification$#',   fn() => AuthController::sendVerification()],
    ['GET',    '#^/auth/verify-email$#',        fn() => AuthController::verifyEmail()],
    ['POST',   '#^/auth/change-email$#',        fn() => AuthController::changeEmail()],
    ['GET',    '#^/unsubscribe$#',              fn() => AuthController::unsubscribe(false)],
    ['POST',   '#^/unsubscribe$#',              fn() => AuthController::unsubscribe(true)],

    // public data
    ['GET',    '#^/categories$#',               fn() => JobController::categories()],
    ['GET',    '#^/settings$#',                 fn() => AdminSettingsController::publicSettings()],
    ['GET',    '#^/settings/public$#',          fn() => AdminSettingsController::publicSettings()],
    ['GET',    '#^/currencies$#',               fn() => AdminCurrencyController::publicList()],
    ['GET',    '#^/search/suggest$#',           fn() => JobController::suggest()],
    ['GET',    '#^/avatar/(\d+)$#',             fn($id) => ProfileController::avatar((int)$id)],

    // jobs
    ['GET',    '#^/jobs/count$#',               fn() => JobController::count()],
    ['GET',    '#^/jobs$#',                     fn() => JobController::list()],
    ['POST',   '#^/jobs$#',                     fn() => JobController::create()],
    ['GET',    '#^/jobs/(\d+)$#',               fn($id) => JobController::show((int)$id)],
    ['PUT',    '#^/jobs/(\d+)$#',               fn($id) => JobController::update((int)$id)],
    ['DELETE', '#^/jobs/(\d+)$#',               fn($id) => JobController::delete((int)$id)],
    ['POST',   '#^/jobs/(\d+)/view$#',          fn($id) => JobController::view((int)$id)],
    // Applications are handled directly between seekers and employers via WhatsApp.
    ['POST',   '#^/jobs/(\d+)/save$#',          fn($id) => JobController::save((int)$id)],
    ['DELETE', '#^/jobs/(\d+)/save$#',          fn($id) => JobController::unsave((int)$id)],
    ['POST',   '#^/jobs/(\d+)/report$#',        fn($id) => ReportController::create((int)$id)],
    ['GET',    '#^/saved-jobs$#',               fn() => JobController::saved()],
    ['GET',    '#^/me/recommendations$#',       fn() => JobController::recommendations()],
    ['GET',    '#^/me/recent$#',                fn() => JobController::recent()],

    // applications
    ['GET',    '#^/applications$#',             fn() => ApplicationController::mine()],
    ['PATCH',  '#^/applications/bulk$#',        fn() => ApplicationController::bulk()],
    ['GET',    '#^/applications/job/(\d+)$#',   fn($id) => ApplicationController::forJob((int)$id)],
    ['GET',    '#^/applications/(\d+)/resume$#', fn($id) => ApplicationController::resume((int)$id)],
    ['POST',   '#^/applications/(\d+)/withdraw$#', fn($id) => ApplicationController::withdraw((int)$id)],
    ['PATCH',  '#^/applications/(\d+)$#',       fn($id) => ApplicationController::updateStatus((int)$id)],

    // profile
    ['GET',    '#^/profile$#',                  fn() => ProfileController::show()],
    ['PUT',    '#^/profile$#',                  fn() => ProfileController::update()],
    ['PUT',    '#^/profile/email-settings$#',   fn() => ProfileController::updateEmailSettings()],
    ['PUT',    '#^/profile/locale$#',           fn() => ProfileController::updateLocale()],
    ['PUT',    '#^/profile/preferred-currency$#', fn() => ProfileController::updatePreferredCurrency()],
    ['POST',   '#^/profile/resume$#',           fn() => ProfileController::uploadResume()],
    ['GET',    '#^/profile/resume$#',           fn() => ProfileController::myResume()],
    ['POST',   '#^/profile/avatar$#',           fn() => ProfileController::uploadAvatar()],

    // notifications / feedback
    ['GET',    '#^/notifications$#',            fn() => NotificationController::list()],
    ['POST',   '#^/notifications/read-all$#',   fn() => NotificationController::readAll()],
    ['PATCH',  '#^/notifications/(\d+)/read$#', fn($id) => NotificationController::read((int)$id)],
    ['POST',   '#^/notifications/test-email$#', fn() => AdminEmailController::selfTest()],
    ['POST',   '#^/feedback$#',                 fn() => FeedbackController::create()],

    // payments
    ['POST',   '#^/payments/create-checkout$#', fn() => PaymentController::createCheckout()],
    ['POST',   '#^/payments/webhook$#',         fn() => PaymentController::webhook()],

    // admin
    ['POST',   '#^/admin/login$#',              fn() => AuthController::adminLogin()],
    ['GET',    '#^/admin/csrf$#',               fn() => AdminController::csrf()],
    ['POST',   '#^/admin/refresh$#',            fn() => AdminController::refresh()],
    ['GET',    '#^/admin/stats$#',              fn() => AdminController::stats()],
    ['GET',    '#^/admin/users$#',              fn() => AdminController::users()],
    ['GET',    '#^/admin/users/export$#',       fn() => AdminToolsController::usersExport()],
    ['POST',   '#^/admin/users/bulk$#',         fn() => AdminToolsController::usersBulk()],
    ['POST',   '#^/admin/users/email$#',        fn() => AdminToolsController::usersEmail()],
    ['PATCH',  '#^/admin/users/(\d+)/suspend$#', fn($id) => AdminController::suspend((int)$id)],
    ['PATCH',  '#^/admin/users/(\d+)/role$#',   fn($id) => AdminController::changeRole((int)$id)],
    ['DELETE', '#^/admin/users/(\d+)$#',        fn($id) => AdminController::deleteUser((int)$id)],
    ['POST',   '#^/admin/impersonate/(\d+)$#',  fn($id) => AdminController::impersonate((int)$id)],
    ['POST',   '#^/admin/impersonation/end$#',  fn() => AdminController::endImpersonation()],
    ['GET',    '#^/admin/admins$#',             fn() => AdminController::admins()],
    ['POST',   '#^/admin/admins$#',             fn() => AdminController::createAdmin()],
    ['GET',    '#^/admin/jobs$#',               fn() => AdminController::jobs()],
    ['POST',   '#^/admin/jobs/bulk$#',          fn() => AdminToolsController::jobsBulk()],
    ['PATCH',  '#^/admin/jobs/(\d+)/approve$#', fn($id) => AdminController::approveJob((int)$id)],
    ['PATCH',  '#^/admin/jobs/(\d+)/reject$#',  fn($id) => AdminController::rejectJob((int)$id)],
    ['DELETE', '#^/admin/jobs/(\d+)$#',         fn($id) => AdminController::deleteJob((int)$id)],
    ['POST',   '#^/admin/categories$#',         fn() => AdminController::createCategory()],
    ['PUT',    '#^/admin/categories/(\d+)$#',   fn($id) => AdminController::updateCategory((int)$id)],
    ['DELETE', '#^/admin/categories/(\d+)$#',   fn($id) => AdminController::deleteCategory((int)$id)],
    ['GET',    '#^/admin/donations$#',          fn() => AdminController::donations()],
    ['POST',   '#^/admin/donations/(\d+)/refund$#', fn($id) => AdminToolsController::refund((int)$id)],
    ['GET',    '#^/admin/audit-logs$#',         fn() => AdminController::auditLogs()],
    ['GET',    '#^/admin/settings$#',           fn() => AdminSettingsController::get()],
    ['PUT',    '#^/admin/settings$#',           fn() => AdminSettingsController::update()],
    ['POST',   '#^/admin/backup$#',             fn() => AdminController::backup()],
    ['POST',   '#^/admin/2fa/setup$#',          fn() => AdminController::twoFaSetup()],
    ['POST',   '#^/admin/2fa/enable$#',         fn() => AdminController::twoFaEnable()],
    ['POST',   '#^/admin/2fa/disable$#',        fn() => AdminController::twoFaDisable()],
    ['GET',    '#^/admin/reports$#',            fn() => ReportController::adminList()],
    ['PATCH',  '#^/admin/reports/(\d+)$#',      fn($id) => ReportController::adminUpdate((int)$id)],
    ['GET',    '#^/admin/feedback$#',           fn() => FeedbackController::adminList()],

    // currencies (super admin)
    ['GET',    '#^/admin/currencies$#',         fn() => AdminCurrencyController::list()],
    ['POST',   '#^/admin/currencies$#',         fn() => AdminCurrencyController::create()],
    ['POST',   '#^/admin/currencies/refresh$#', fn() => AdminCurrencyController::refresh()],
    ['PUT',    '#^/admin/currencies/([A-Za-z]{3})$#',          fn($c) => AdminCurrencyController::update($c)],
    ['DELETE', '#^/admin/currencies/([A-Za-z]{3})$#',          fn($c) => AdminCurrencyController::delete($c)],
    ['PATCH',  '#^/admin/currencies/([A-Za-z]{3})/default$#',  fn($c) => AdminCurrencyController::setDefault($c)],
    ['PATCH',  '#^/admin/currencies/([A-Za-z]{3})/toggle$#',   fn($c) => AdminCurrencyController::toggle($c)],
    ['GET',    '#^/admin/currencies/([A-Za-z]{3})/history$#',  fn($c) => AdminCurrencyController::history($c)],
    ['PUT',    '#^/admin/currencies/([A-Za-z]{3})/rate$#',     fn($c) => AdminCurrencyController::update($c)],

    // email health, analytics, system health
    ['GET',    '#^/admin/email/health$#',       fn() => AdminEmailController::health()],
    ['POST',   '#^/admin/email/test$#',         fn() => AdminEmailController::test()],
    ['POST',   '#^/admin/email/retry/(\d+)$#',  fn($id) => AdminEmailController::retry((int)$id)],
    ['GET',    '#^/admin/analytics$#',          fn() => AdminToolsController::analytics()],
    ['GET',    '#^/admin/analytics/export$#',   fn() => AdminToolsController::analyticsExport()],
    ['GET',    '#^/admin/system-health$#',      fn() => AdminToolsController::systemHealth()],
    ['POST',   '#^/admin/system-health/check$#', fn() => AdminToolsController::runCheck()],
];

$pathMatched = false;
foreach ($routes as [$m, $re, $handler]) {
    if (preg_match($re, $path, $mm)) {
        $pathMatched = true;
        if ($m === $method) {
            array_shift($mm);
            $handler(...$mm);
            exit;
        }
    }
}
Response::error($pathMatched ? 'Method not allowed' : 'Not found', $pathMatched ? 405 : 404);
