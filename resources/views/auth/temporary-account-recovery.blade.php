<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive">
<title>ARNA | Temporary Account Recovery</title>
<style>
:root{color-scheme:light; font-family:Inter,"Noto Sans Ethiopic",system-ui,sans-serif;color:#172b43;background:#f3f6fa}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px}
.panel{width:min(760px,100%);background:#fff;border:1px solid #dce5ef;border-radius:20px;padding:clamp(22px,5vw,42px);box-shadow:0 18px 55px #123d6814}
.brand{display:flex;align-items:center;gap:12px;margin-bottom:22px}.mark{display:grid;place-items:center;width:42px;height:42px;border-radius:12px;background:#123d68;color:#fff;font-weight:800;letter-spacing:.04em}.eyebrow{font-size:.75rem;letter-spacing:.12em;text-transform:uppercase;color:#60738a;font-weight:750}
h1{margin:0 0 8px;font-size:clamp(1.45rem,4vw,1.85rem);color:#123d68}.sub{color:#60738a;line-height:1.65;margin:0 0 22px}
.notice{background:#fff8e6;border:1px solid #ead9a5;border-radius:12px;padding:14px 16px;font-size:.9rem;line-height:1.6;margin-bottom:22px}
.section-title{font-size:1rem;color:#123d68;margin:24px 0 12px;padding-bottom:8px;border-bottom:1px solid #e8eef4}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:16px}.field{display:grid;gap:7px;min-width:0}.wide{grid-column:1/-1}
label{font-size:.87rem;font-weight:680;color:#263b52}
input{width:100%;min-width:0;padding:12px 13px;border:1px solid #cbd6e2;border-radius:10px;background:#fff;color:#172b43;font:inherit}
input:focus{outline:3px solid #1769aa25;border-color:#1769aa}
input[readonly]{background:#f3f6fa;color:#53657a}
.password-wrap{display:flex;gap:8px}.password-wrap input{flex:1}
.toggle{flex:0 0 auto;border:1px solid #cbd6e2;background:#f7f9fc;color:#123d68;border-radius:9px;padding:0 12px;font:inherit;font-size:.82rem;font-weight:700;cursor:pointer}
.toggle:hover{background:#edf3f9}.toggle:focus-visible,button:focus-visible{outline:3px solid #1769aa55;outline-offset:2px}
.hint{font-size:.78rem;color:#687b90;line-height:1.5}.meter{height:6px;border-radius:99px;background:#e7edf3;overflow:hidden;margin-top:2px}.meter>span{display:block;height:100%;width:0;background:#7892aa;transition:width .15s ease,background .15s ease}
.status{font-size:.78rem;min-height:1.2em;color:#60738a}.status.good{color:#187447}.status.bad{color:#a32626}
.errors{color:#8f2020;background:#fff1f1;border:1px solid #f1cccc;padding:12px 16px;border-radius:10px;margin-bottom:16px}
.actions{margin-top:22px}button[type=submit]{width:100%;border:0;border-radius:11px;padding:14px 18px;background:#123d68;color:white;font:inherit;font-weight:750;cursor:pointer}button[type=submit]:hover{background:#0c3156}button[type=submit]:disabled{opacity:.55;cursor:not-allowed}
.footer{margin-top:22px;color:#748398;font-size:.78rem;text-align:center;line-height:1.5}
@media(max-width:600px){body{padding:12px;align-items:start}.panel{padding:22px 18px;border-radius:15px}.grid{grid-template-columns:1fr}.wide{grid-column:auto}.password-wrap{gap:6px}.toggle{padding:0 10px}}
</style>
</head>
<body>
<main class="panel">
<div class="brand"><div class="mark" aria-hidden="true">A</div><div><div class="eyebrow">ARNA · Secure account assistance</div><div class="hint">Temporary recovery process</div></div></div>
<h1>Reset your account password</h1>
<p class="sub">Create a new password and, if necessary, correct the account's supported login identifiers. Fields marked optional can be left unchanged.</p>
<div class="notice"><strong>Security notice:</strong> This page works only with a valid, unexpired, single-use recovery token issued by an authorized administrator. Keep this page and its URL private. A password reset revokes existing device sessions. It does not reset authenticator enrollment or device PINs.</div>
@if ($errors->any())<div class="errors" role="alert" aria-live="assertive"><strong>Recovery was not completed.</strong><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<form id="recovery-form" method="post" action="{{ route('temporary-account-recovery.store') }}" autocomplete="off">
@csrf
<input type="hidden" name="token" value="{{ $token }}">
<div class="grid">
<div class="field wide"><label for="email">Current account email</label><input id="email" name="email" type="email" required readonly value="{{ old('email', $email) }}" autocomplete="username"><span class="hint">This address is bound to the one-time recovery token.</span></div>
</div>
<h2 class="section-title">Choose a new password</h2>
<div class="grid">
<div class="field">
<label for="password">New password</label>
<div class="password-wrap"><input id="password" name="password" type="password" minlength="6" maxlength="255" required autocomplete="new-password" aria-describedby="password-help password-strength"><button class="toggle" type="button" data-toggle="password" aria-controls="password" aria-pressed="false">Show</button></div>
<span id="password-help" class="hint">Minimum 6 characters. A longer, unique password is recommended.</span>
<div class="meter" id="password-strength" role="meter" aria-label="Password strength" aria-valuemin="0" aria-valuemax="4" aria-valuenow="0"><span id="strength-fill"></span></div>
<span id="strength-text" class="status" aria-live="polite">Password strength will appear here.</span>
</div>
<div class="field">
<label for="password_confirmation">Confirm new password</label>
<div class="password-wrap"><input id="password_confirmation" name="password_confirmation" type="password" minlength="6" maxlength="255" required autocomplete="new-password" aria-describedby="confirmation-status"><button class="toggle" type="button" data-toggle="password_confirmation" aria-controls="password_confirmation" aria-pressed="false">Show</button></div>
<span id="confirmation-status" class="status" aria-live="polite">Re-enter your new password.</span>
</div>
</div>
<h2 class="section-title">Account identifiers <span class="hint">(optional)</span></h2>
<div class="grid">
<div class="field"><label for="new_email">Correct email</label><input id="new_email" name="new_email" type="email" value="{{ old('new_email') }}" autocomplete="off"></div>
<div class="field"><label for="username">Username</label><input id="username" name="username" value="{{ old('username') }}" autocomplete="off"></div>
<div class="field"><label for="phone">Phone number</label><input id="phone" name="phone" value="{{ old('phone') }}" autocomplete="off"></div>
<div class="field"><label for="shareholder_number">Shareholder number</label><input id="shareholder_number" name="shareholder_number" value="{{ old('shareholder_number') }}" autocomplete="off"></div>
<div class="field"><label for="employee_number">Employee number</label><input id="employee_number" name="employee_number" value="{{ old('employee_number') }}" autocomplete="off"></div>
<div class="field"><label for="wallet_account_number">Wallet account number</label><input id="wallet_account_number" name="wallet_account_number" value="{{ old('wallet_account_number') }}" autocomplete="off"></div>
</div>
<p class="hint">Identifier changes are accepted only when the corresponding account record exists, the field is supported by the current database schema, and the new value is not already assigned. Changing an email or phone clears its verification status until it is verified again.</p>
<div class="actions"><button id="submit-button" type="submit">Verify token and reset password</button></div>
</form>
<div class="footer">Temporary recovery interface · ARNA · Recovery actions are audited</div>
</main>
<script>
(() => {
 const password = document.getElementById('password');
 const confirmation = document.getElementById('password_confirmation');
 const confirmStatus = document.getElementById('confirmation-status');
 const strengthText = document.getElementById('strength-text');
 const strengthMeter = document.getElementById('password-strength');
 const strengthFill = document.getElementById('strength-fill');
 const form = document.getElementById('recovery-form');
 const submit = document.getElementById('submit-button');
 document.querySelectorAll('[data-toggle]').forEach(button => {
   button.addEventListener('click', () => {
     const field = document.getElementById(button.dataset.toggle);
     const reveal = field.type === 'password';
     field.type = reveal ? 'text' : 'password';
     button.textContent = reveal ? 'Hide' : 'Show';
     button.setAttribute('aria-pressed', String(reveal));
     field.focus();
   });
 });
 function updateStrength() {
   const value = password.value;
   let score = 0;
   if (value.length >= 6) score++;
   if (value.length >= 10) score++;
   if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score++;
   if (/\d/.test(value)) score++;
   if (/[^A-Za-z0-9]/.test(value)) score++;
   score = Math.min(score, 4);
   const labels = ['Enter a password.', 'Basic — consider making it longer.', 'Fair — add more variety.', 'Good password.', 'Strong password.'];
   strengthFill.style.width = (score * 25) + '%';
   strengthMeter.setAttribute('aria-valuenow', String(score));
   strengthText.textContent = value ? labels[score] : labels[0];
   strengthText.className = 'status' + (score >= 3 ? ' good' : '');
 }
 function updateConfirmation() {
   if (!confirmation.value) {
     confirmStatus.textContent = 'Re-enter your new password.';
     confirmStatus.className = 'status';
     confirmation.setCustomValidity('');
   } else if (password.value !== confirmation.value) {
     confirmStatus.textContent = 'Passwords do not match yet.';
     confirmStatus.className = 'status bad';
     confirmation.setCustomValidity('Passwords do not match.');
   } else {
     confirmStatus.textContent = 'Passwords match.';
     confirmStatus.className = 'status good';
     confirmation.setCustomValidity('');
   }
 }
 password.addEventListener('input', () => { updateStrength(); updateConfirmation(); });
 confirmation.addEventListener('input', updateConfirmation);
 form.addEventListener('submit', event => {
   updateConfirmation();
   if (password.value.length < 6 || password.value !== confirmation.value) {
     event.preventDefault();
     if (password.value.length < 6) password.setCustomValidity('Password must be at least 6 characters.');
     else password.setCustomValidity('');
     form.reportValidity();
   } else {
     password.setCustomValidity('');
     submit.disabled = true;
     submit.textContent = 'Submitting securely…';
   }
 });
})();
</script>
</body>
</html>
