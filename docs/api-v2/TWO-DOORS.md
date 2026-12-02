# Two doors: shreehariglobal.in and shreehariglobal.network

2 Dec 2026, av1 Session A, item i. One webroot and one database serve two sites:

| Door | Host | App name | Who uses it |
|---|---|---|---|
| Customer door | `www.shreehariglobal.in` (and the bare `shreehariglobal.in`), from `APP_URL` | S Hari Travel | Passengers: search, book, pay, tickets, the customer portal. Agents may also browse it, signed in or not. |
| Staff door | `shreehariglobal.network` (and `www.`), from the `staff_domain` setting | S Hari Manage | Staff, counters, agents, drivers' office tools: everything under `/admin/`, `/team/`, `/me/`, join forms. |

The code that tells them apart is in `includes/opshub.php`, section 5:

- `OpsHub::onStaffHost(?host)`: true only on the staff host, and never when that host is also a customer host (localhost or a one-domain test install).
- `OpsHub::staffHost()` / `OpsHub::staffBase()` / `OpsHub::staffUrl(path)`: build staff links. On live they give `https://shreehariglobal.network`; on localhost or a test box they give `APP_URL`, so one machine can run everything.
- `OpsHub::enforceStaffDoor()`: a staff page (GET/HEAD) opened on the customer door gets a 302 to the same path on the staff door. Setting `staff_door_only = 0` turns it off.
- `OpsHub::enforceStaffRoot()`: `/` on the staff door is the lock screen (`/admin/login.php`). Setting `staff_root_lock = 0` turns it off.

## Cookies: two separate sessions

The session cookie (`SESSION_NAME`, set in `includes/bootstrap.php` section 5) is:

- host-only (`domain` is empty), so the browser keeps one cookie for `.in` and a different one for `.network`;
- `SameSite=Lax`, `HttpOnly`, `Secure` on HTTPS, `path=/`.

A person signed in on `.in` is therefore **not** signed in on `.network`, and the reverse is also true. The same applies to the "stay signed in" cookies (`shg_rm` staff, `shg_crm` passenger): each host has its own.

This is on purpose. A cookie shared across domains is not possible (`.in` and `.network` are different registrable domains), and a copied session would let one site's bug or XSS open the other site's money screens.

## Moving from `.in` to `.network`: the one-time hand-off

Staff who are signed in on the customer door (for example an agent who signed in on the passenger site's "Agent" button) need one tap to reach their panel on the staff door without typing the password again. Session A built this in `api/v2/h/auth.php` and `includes/apitokens.php`:

```
.in page (signed-in staff session, cookie)          .network
-----------------------------------------           -------------------------------------------
"Agent panel" button
  POST /api/v2/auth/handoff
    header X-CSRF-Token: <from /api/csrf.php>
  <- 200 {ok:true, data:{url, expires_in:60}}
  location.href = data.url  -------------------->   GET /api/v2/auth/handoff/<32 hex code>
                                                      code checked once (api_handoffs)
                                                      Auth::openAdminWithoutPassword($admin, 'handoff')
                                                    <- 302 /admin/home.php + new .network session cookie
```

Rules (all in code today):

- **60 seconds, single use.** `ApiTokens::HANDOFF_TTL = 60`. Redeem is one `UPDATE ... WHERE used_at IS NULL AND expires_at > now`, so two tabs or a replay cannot both win.
- **Hashed.** `api_handoffs.code_hash` stores `sha256(code)`; the code itself is never stored or logged. The row also keeps `admin_id`, `from_host`, `ip`, `created_at`, `expires_at`, `used_at`.
- **Cookie sessions only.** Create refuses a bearer token (`BAD_REQUEST`): the hand-off is for the web page, not the app.
- **Audited.** Create writes audit `api.handoff.create`; a good redeem writes `admin.login.handoff` (from `Auth::openAdminWithoutPassword`).
- **Redeem refuses** an account that is switched off (`is_active = 0`), has no password yet, is locked (`locked_until` in the future) or uses 2FA. These answer 403 `FORBIDDEN` with the reason. A used, expired or unknown code answers 401 `HANDOFF_INVALID`.
- **Switches.** Both routes sit behind `api_v2_on` (whole v2) and `api_v2_auth_on`. With either OFF they answer 404 `API_OFF` and the button must fall back to the old link (`OpsHub::staffUrl('/admin/login.php')`).
- **Rate limit.** 10 calls per 600 s on each route.

### What Session B's `.in` UI should do

1. Show the "Agent panel" button **only** when the page knows a staff session is signed in on the customer door (the boot data / `GET /api/v2/me` says the subject is staff). Never show it to a passenger or a signed-out visitor.
2. On tap: `POST /api/v2/auth/handoff` with `credentials: 'same-origin'` and the `X-CSRF-Token` header. Do not cache the answer.
3. On `ok:true`: `location.href = data.url` right away (the link dies in 60 s). Do not show, copy, share or store the URL.
4. On any failure (`API_OFF`, `AUTH_REQUIRED`, `CSRF`, `RATE_LIMITED`, network): open `https://shreehariglobal.network/admin/login.php` (from the boot data's staff base) so the person signs in there the normal way.

## noindex on the staff door

Every response on the staff host carries `X-Robots-Tag: noindex, nofollow`.

- Live nginx already sends it on `.network` (seen on the 302 from `https://shreehariglobal.network/`).
- PHP adds it as well: `OpsHub::sendStaffNoindex()`, called from `includes/bootstrap.php` section 6 just before `enforceStaffDoor()`. It does nothing in the CLI, after output has started, when a page already set its own `X-Robots-Tag`, and on any host where `OpsHub::wantsNoindex(host)` is false. That is every customer host, localhost and test hosts, so the customer door's output does not change.

## Health card: are both doors answering?

`cron/health-heartbeat.php` (hourly) now also opens each door once:

- `OpsHub::doorUrls()`: on live (`APP_ENV = production` on the real customer host), `APP_URL/` and `https://<staff_domain>/admin/login.php`. Anywhere else, both are on `APP_URL`, so a dev box or a test never calls the internet.
- `OpsHub::checkDoor(url)`: one GET, 10 s timeout, no redirects followed. Any 2xx or 3xx counts as up; it records the status and the time in ms.
- A door that is down opens a health incident `door_down` / `door.down.in` or `door.down.network` through `Health::open` (the same path as every other heartbeat card). It is a warning the first time and critical when the check before it also failed. It clears itself (`Health::resolve`) on the next good check. No WhatsApp, SMS or AiSensy message is sent.
- The result is stored in the heartbeat's own `cron_runs.last_result` as `"doors":{"in":[status,ms],"network":[status,ms]}`, so no new table is needed. `admin/health.php` shows the **Two doors** card from `OpsHub::doorStatus(Health::heartbeats())`.
- Switch: setting `door_check_on` (default OFF on production; turn it on in Easy Settings / settings after the first manual heartbeat shows both doors 200/302).

## What is NOT done

- No shared cookie domain and no cross-host session copy. The two sessions stay separate. Only the one-time code crosses, and it opens a new session on `.network`.
- No hand-off in the other direction (`.network` to `.in`). The staff door's links to customer pages open them signed out, as before.
- No hand-off for app (bearer token) callers. The apps sign in on each door with their own token.
- No DNS, nginx or certificate change. The health card only reports.
