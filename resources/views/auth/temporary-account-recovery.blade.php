<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive">
<title>ARNA | Temporary Account Recovery</title>
<style>
:root{font-family:Inter,"Noto Sans Ethiopic",system-ui,sans-serif;color:#172b43;background:#f4f7fb}*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px}.panel{width:min(720px,100%);background:white;border:1px solid #dce5ef;border-radius:18px;padding:clamp(22px,5vw,42px);box-shadow:0 18px 55px #123d6814}h1{margin:0 0 8px;font-size:1.7rem;color:#123d68}.sub{color:#60738a;line-height:1.6;margin:0 0 24px}.notice{background:#fff8e6;border:1px solid #ead9a5;border-radius:10px;padding:13px 15px;font-size:.9rem;line-height:1.55;margin-bottom:22px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:15px}.field{display:grid;gap:6px}.wide{grid-column:1/-1}label{font-size:.86rem;font-weight:650}input{width:100%;padding:12px;border:1px solid #cbd6e2;border-radius:9px;font:inherit}input:focus{outline:3px solid #1769aa25;border-color:#1769aa}.errors{color:#a32626;background:#fff1f1;padding:12px 16px;border-radius:9px;margin-bottom:16px}button{margin-top:20px;width:100%;border:0;border-radius:10px;padding:14px;background:#123d68;color:white;font:inherit;font-weight:700;cursor:pointer}small{color:#64748b;line-height:1.5}.footer{margin-top:22px;color:#748398;font-size:.78rem;text-align:center}@media(max-width:560px){.grid{grid-template-columns:1fr}.wide{grid-column:auto}}
</style>
</head>
<body><main class="panel">
<h1>ARNA Temporary Account Recovery</h1>
<p class="sub">Reset one account's password and, where supported by the current database schema, correct its login identifiers.</p>
<div class="notice"><strong>Security notice:</strong> This page requires a valid, unexpired, single-use recovery token issued by an authorized administrator. Never share this page's URL or token. A password reset does not prove identity by itself; independently verify the account holder before issuing a token.</div>
@if ($errors->any())<div class="errors"><strong>Recovery was not completed.</strong><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<form method="post" action="{{ route('temporary-account-recovery.store') }}" autocomplete="off">
@csrf
<input type="hidden" name="token" value="{{ $token }}">
<div class="grid">
<div class="field wide"><label for="email">Current account email (token-bound)</label><input id="email" name="email" type="email" required readonly value="{{ old('email', $email) }}"></div>
<div class="field"><label for="password">New password (12+ characters)</label><input id="password" name="password" type="password" minlength="12" required autocomplete="new-password"></div>
<div class="field"><label for="password_confirmation">Confirm new password</label><input id="password_confirmation" name="password_confirmation" type="password" minlength="12" required autocomplete="new-password"></div>
<div class="field"><label for="new_email">Correct email (optional)</label><input id="new_email" name="new_email" type="email" value="{{ old('new_email') }}" autocomplete="off"></div>
<div class="field"><label for="username">Username (optional)</label><input id="username" name="username" value="{{ old('username') }}" autocomplete="off"></div>
<div class="field"><label for="phone">Phone (optional)</label><input id="phone" name="phone" value="{{ old('phone') }}" autocomplete="off"></div>
<div class="field"><label for="shareholder_number">Shareholder number (optional)</label><input id="shareholder_number" name="shareholder_number" value="{{ old('shareholder_number') }}" autocomplete="off"></div>
<div class="field"><label for="employee_number">Employee number (optional)</label><input id="employee_number" name="employee_number" value="{{ old('employee_number') }}" autocomplete="off"></div>
<div class="field"><label for="wallet_account_number">Wallet account number (optional)</label><input id="wallet_account_number" name="wallet_account_number" value="{{ old('wallet_account_number') }}" autocomplete="off"></div>
</div>
<p><small>Identifier changes are accepted only when the corresponding column exists and the new value is not already assigned. Unsupported identifiers must be corrected through the relevant ARNA account-management workflow.</small></p>
<button type="submit">Verify token and reset account</button>
</form>
<div class="footer">Temporary recovery interface · ARNA · All actions are audited</div>
</main></body></html>
