# JobSeeker update — job cards, WhatsApp labels, employer forms

- Prevent repeated job cards in the public feed when the same records are returned across page loads; suppress exact duplicate visible job listings.
- Replace the old employer chat CTA with the localized “Chat on WhatsApp” label on job cards and job details.
- Add English, Tigrinya, and Amharic strings for the WhatsApp CTA and number-validation message.
- Make edit-job field population use explicit form controls so saved values consistently appear in the edit form.
- Prefill new job forms from the employer's latest job when one exists, leaving title and description blank for the new vacancy. If no prior job exists, prefill available profile phone/location details. Values remain editable before publishing.

No production deployment or live database changes are included in this archive.
