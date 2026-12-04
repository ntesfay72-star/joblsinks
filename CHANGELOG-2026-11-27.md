# JobSeeker maintenance update — 2026-11-27

## Fixed
- Fixed the Employer > My Jobs runtime exception `Cannot set properties of null (setting 'innerHTML')`.
- Added the missing `#summary` element expected by `public/assets/js/employer.js`.
- Made the My Jobs summary renderer defensive when the summary element is absent, so a layout mismatch no longer crashes the entire page.
- Made My Jobs fetch bypass cached GET responses and validate the API response shape before rendering.
- Improved the My Jobs error state to show the API error and provide a retry action.
- Added responsive styling for employer performance summary cards.
- Restored the requested `Powered by Dana Software Solutions` footer credit through the shared footer renderer.

## Deployment
- Upload/replace the project files from this archive, preserving your existing `.env` and uploaded user files.
- No database migration is required for these changes.
- Clear the browser cache/service-worker cache or hard-refresh after deployment so the updated JavaScript and HTML are loaded.

## Validation
- PHP syntax checks passed for all PHP files under `api/`.
- JavaScript syntax checks passed for all JavaScript files under `public/`.
- JSON files under `public/` parsed successfully.
- ZIP integrity check passed.

Live hosting, SMTP delivery, and database-backed workflow tests still require the deployed hosting environment and its database credentials.


## Follow-up reload/API hardening
- Hardened employer job/applicant list parsing against empty or malformed API payloads.
- Changed My Jobs retry to re-fetch the list in place without a full page reload.
- The API wrapper now reports successful-but-empty GET responses as a clear retryable API error instead of allowing null payload property errors.
- Bumped the service-worker cache version so deployed browsers discard the previous cached JavaScript bundle and fetch the corrected assets.

- Added a prominent WhatsApp contact link to every eligible active job card (including saved-job cards), labelled ‘Chat with Employer – No CV Required’. The link appears only when the employer selected WhatsApp/Both and supplied a valid international number; expired or closed jobs do not show it.
- Included WhatsApp contact fields in public job-list and saved-job API responses, and bumped the service-worker cache version.

- Fixed employer WhatsApp number entry: the field is visible by default for WhatsApp contact, local South Sudan numbers are normalized to the +211 international format, and validation now gives accepted examples.
