const email = String(new URLSearchParams(location.search).get('email') || '').trim().toLowerCase();
location.replace('/verify-pending.html' + (email ? '?email=' + encodeURIComponent(email) : ''));
