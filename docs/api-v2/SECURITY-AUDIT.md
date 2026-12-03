# Security audit — API v1 + v2 (Part 6 / sec1, 3 Dec 2026)

Scope: every public endpoint that takes an OTP, a login, a PNR, a phone number or a payment (`api/*.php`,
112 files, and `/api/v2`), OTP abuse, role leaks, session / cookie flags. Method: read the code paths, then
prove each real issue with a failing HTTP or CLI test before fixing it. Every fix is the smallest change,
keeps v1 byte-compatible, and has a regression test:

- `tests/sec1-security-http-test.php` (HTTP, dev server on the test DB)
- `tests/sec1-platform-test.php` (CLI)

## Fixed (each with a regression test)

| # | Issue | Proof (before) | Fix | Test |
|---|---|---|---|---|
| F1 | **v2 OTP request ignored the site-wide OTP ceiling.** `api/otp.php` stops sending after `otp_global_hourly_cap` (150/h) / `otp_global_daily_cap` (800/day) — the guard against SMS / WhatsApp cost pumping from many numbers and IPs. `POST /api/v2/auth/otp/request` had no such ceiling: per-number (6/h) and per-IP route (10/10 min) limits only, so a botnet could send unlimited paid codes. | cap set to 1: a second number still got a code | `v2_auth_global_cap()` in `api/v2/h/auth.php`, the SAME buckets as v1 (`otp_send_global_h` / `_d`), so v1 + v2 share one ceiling; answers `503 OTP_UNAVAILABLE` (customer and staff door) | http `g` |
| F2 | **Staff door told strangers who is on the team.** For a number with no staff account the v2 staff door answered `{sent, resend_in}` (no `channel`) and never 429'd; a real account answered `{sent, channel, resend_in}` and 429'd on a second ask within 60 s. Two tells = enumeration of staff mobile numbers. | key sets differ; 2nd ask 200 vs 429 | `v2_auth_neutral_staff()`: same keys (channel = first of the OTP order), same per-number limits and messages as `Auth::issueOtp` (60 s resend, 6/h, 8/h any) | http `n` |
| F3 | **Office roles could get a 30-day app token without a second factor.** With `login_password_free_on` ON (live today) `Auth::otpDoorRoles()` includes superadmin / manager / accountant, so `/api/v2/auth/otp/verify` (WhatsApp code only) and `/auth/pin` minted ordinary bearer tokens (1 h access, refresh = trust days) for the owner's account. | superadmin verify -> tokens | `ApiV2::tokenRoleOk()`: office roles get a token ONLY with door `admin2fa` (new route below) and only while `api_v2_admin_bearer_on` is on; checked at issue, on every bearer call and on refresh. Other roles unchanged. | http `r`, `t` |
| F4 | **`GET /api/v2/me` leaked account data to an unproven session.** `api/otp.php action=quick` (name + ANY mobile, no code; `customer_otp_skip` default ON) opens a session on someone else's account. v1 hides points / tier / language from it; v2 `/me` returned `loyalty_points`, `loyalty_tier`, `ref_code` (the owner's referral code) and `preferred_lang`. | quick session -> points 777, ref SEC1REF | `api/v2/h/me.php`: those four fields are 0 / '' unless the session proved the number (bearer, or `CustomerProfile::verifiedUserId()`), the v1 rule | http `q` |
| F5 | **`GET /api/v2/home` listed every upcoming ticket of the typed number to an unproven session** (PNR, status, departure) — a quick session on a stranger's mobile showed their trips. | quick session -> the owner's PNR | `HomeFeed::for()` / `customer($id, $onlyPnrs)`: unproven = only the PNRs this browser booked (`Auth::ownPnrs()`), the rule `/me/bookings` and `api/my-bookings.php` already use | http `q`, cli `h` |
| F6 | **Parts 2 + 5 (built in parallel) missed the F4/F5 rule.** `GET /me/loyalty` gave an unproven session the points, tier and the full points history with PNRs; `GET /me/referral` the account ref code; `/me/orders*` + `POST /orders` the account's parcel orders (sender / receiver, payment ref) and let it pay / cancel-request them; `points` in `/quote` + `POST /bookings` could spend the owner's points. Found in the ap26 merge review. | quick session -> 640 points + history; parcel order list | `p2_loyalty.php`: zeros + empty history + `verified:false`, no ref code; `p5_modules.php` `v2_p5_proven()` = 403 FORBIDDEN; `p2_booking.php` `v2_p2_proven()` gates `points` | `tests/ap26-proven-session-test.php` |

## Checked and fine

- **Rate limits.** Every v2 route has a per-caller pair (`ApiV2::rate`, bucket `v2_<route>`, per subject or per IP).
  v1: `api/otp.php` (quick 30/5 min/IP, request 10/5 min/IP + per number + global), `track.php` (40/min/IP + 8 misses/h per phone
  + 30 misses/h per IP = PNR guessing capped), `my-bookings.php`, `payment.php` (proof 20/5 min), `paylive.php`,
  agent / admin / team login doors (`admin_login`, `code_login_*`, `quick_unlock`, `otp_verify` 10/10 min per identifier).
  Only two public files have no limit: `api/paybeacon.php` (always 204, allow-listed kinds, capped rows per booking, no
  oracle) and `api/team-face-login.php` (410 stub). Acceptable.
- **OTP brute force.** 6-digit codes, `otp_verify` 10 tries / 10 min per identifier, codes expire (`OtpService::expiryMinutes`),
  single use. Wrong-code answers do not say whether the number has an account (customer door creates on verify).
- **Agent / counter reading others' data.** `/home` for agent / counter is built from the caller's own id
  (`AgentEarnings`, `AgentWallet::netPosition($adminId)`), never a company figure; `/admin/today` needs `dashboard.view`
  (agent = 403, proven in `av1-api-v2-test` e). v1 agent pages filter by `agent_id = Auth::id()`.
- **Customer reading another booking.** v1 `api/my-bookings.php` (verified = number proven, else own PNRs),
  `download-ticket.php` / `api/ticket-live.php` need the ticket download token `k` (`Ticket::checkDownloadToken`), the session that booked, or a staff permission (agents scoped to their own sales). v2 `/me/bookings` same rule.
- **Staff routes on the customer host.** v2 `auth: staff` routes need a staff subject; a customer cookie or token gets 401/403.
  Cookies are host-only, so a `.in` session never reaches `.network` (handoff = one-time code, 60 s, single use).
- **Session / cookies** (`includes/bootstrap.php`): `HttpOnly`, `SameSite=Lax`, `Secure` on https, `session.use_strict_mode=1`,
  id regenerated at sign-in, idle timeout `session_timeout_min`, admin sessions re-validated against `admins` every 30 s
  (role / active / password stamp). CSRF on every cookie write (v1 `requireCsrf`, v2 `X-CSRF-Token`, 419).
- **Bearer tokens.** Opaque 48-hex, only sha256 stored, refresh rotation with 60 s grace, reuse = whole row revoked + audit,
  bound to a trusted device, revoked when the account goes inactive.

## Findings NOT fixed (bigger than a smallest-change fix; listed for the owner)

| # | Severity | Finding | Suggested next step |
|---|---|---|---|
| N1 | medium | **"Quick" customer sessions are unproven by design** (`customer_otp_skip` ON): anyone can open a session on any mobile and BOOK on that account (a booking then appears in the owner's history once they prove the number). F4/F5 closed the read leaks in v2; there is no per-number / per-hour ceiling on quick sessions (30 / 5 min per IP only). | Owner decision: turn `customer_otp_skip` OFF once WhatsApp delivery works (Meta billing), or add a per-number quick cap. |
| N2 | low | **Residual staff-door oracle when delivery fails.** If WhatsApp / AiSensy cannot deliver to a REAL staff number the v2 staff door answers `503 OTP_UNAVAILABLE` (or `sent:false`), while an unknown number gets the neutral `sent:true`. Also `channel` may differ when the first channel fails and the second delivers. | Answer `sent:true` + first channel for real accounts too and keep the failure in the OTP log only (changes v1-compatible behaviour of the app's "code not sent" hint — needs B / owner). |
| N3 | low | `Security::isHttps()` trusts `X-Forwarded-Proto`. Only affects the cookie `Secure` flag; nginx on the VPS terminates TLS itself, so a forged header can only make a cookie MORE strict. | Leave; note if a CDN / proxy is ever put in front. |
| N4 | low | `/admin/*` pages answer on the `.in` host too (the staff door is meant to be `.network`). Cookies are host-only, so a `.in` admin session is separate; no data crosses. | nginx: 404 `/admin/` on the `.in` server block when the two-app split is final (deploy step, not code). |
| N5 | info | `api/paybeacon.php` has no rate limit (cheap 204, capped rows per booking, no oracle). | Add `rateLimit('paybeacon', ip, 120, 60)` if logs ever show abuse. |
| N6 | info | v2 `/me/bookings` for a verified customer whose `users.phone` is empty matches `contact_phone = ''` rows. No real account has an empty phone (signup needs one); placeholder bookings use `isPlaceholderPhone` and are filtered. | Guard `phone <> ''` in a later Part 2 pass. |

## Office app tokens (new, behind `api_v2_admin_bearer_on`, default OFF)

`POST /api/v2/auth/admin/token` — superadmin / manager / accountant only, cookie carrier only (a bearer cannot mint
another), on top of a web sign-in that was a password / PIN / pattern (a session opened by a WhatsApp code alone,
a remembered device, face, birth date or passkey gets `403 ADMIN_2FA_REQUIRED` before either second step), plus a second step NOW: a WhatsApp code to
the account's own number (`Auth::issueOtp` + `OtpService::deliver`, identifier `v2admin:<id>`, same limits) or a
passkey assertion of that account (`Passkeys::assert`). Token door `admin2fa`: access 15 min, refresh 12 h (never
extended by refresh). Switch OFF = the route 404s, existing `admin2fa` tokens fail on their next call (403 `ROLE_NOT_ALLOWED`) and
refresh (401 `ROLE_NOT_ALLOWED`, token revoked with the reason "office tokens switched off"). Audit: `api.admin_token`, `api.admin_token.code`, `api.admin_token.refused`. With the switch OFF the
office roles stay cookie-only, exactly as before.

## Indexes (`database/upgrade-2026-12-03-sec1-indexes.sql`)

Hot WHERE clauses of the money / ticket / OTP paths were checked against `SHOW INDEX`; one was really missing:
`bookings.alt_phone` — `wabot.php`, `walocal.php`, `travelhelp.php` look up `(contact_phone = :p OR alt_phone = :p2)`
on every WhatsApp message. Before: `range` on `ix_bookings_status`, all active rows read; after: `index_merge`
`union(ix_bookings_phone, ix_bookings_alt_phone)`. Added with `ADD INDEX IF NOT EXISTS …, ALGORITHM=INPLACE, LOCK=NONE`
(no table lock, idempotent). All other checked columns already had an index.
