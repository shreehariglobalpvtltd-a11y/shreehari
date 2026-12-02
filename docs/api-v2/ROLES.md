# API v2 — roles and permissions

There are **no** `roles` / `permissions` / `role_permissions` tables, on purpose: the blueprint PDF asks for them, but
they would be a second source of truth beside the code. Permissions stay where they are:

- `Auth::ROLE_PERMISSIONS` (defaults per role) + `Auth::PERMISSION_CATALOG` (every permission with its label), `includes/auth.php`
- setting `role_permissions_override` (the office's per-role ticks, admin/roles page) applied by `Auth::rolePermissions($role)`
- extra grants per person in `admins.permissions` (JSON), re-read every 30 s by `Auth::admin()`
- `Auth::can($perm)`: superadmin = everything; otherwise role perms + personal extras

v2 never decides permissions itself: `GET /me` returns `role` + `perms[]` exactly as `Auth::rolePermissions()` (+ extras)
computes them, and a route with `perm` calls `Auth::can()`.

## Blueprint name → what it is in our database

| Blueprint (PDF) | Our table / role | v2 `subject.kind` | v2 `subject.role` |
|---|---|---|---|
| customer | `users` (role `customer`; `agent` rows here are old customer-side agent accounts) | `customer` | `customer` |
| agent | `admins.role = agent` | `staff` | `agent` |
| counter | `admins.role = counter` | `staff` | `counter` |
| staff | `admins.role` in `operations`, `support`, `official` | `staff` | that role |
| scanner (QR boarding) | `admins.role = scanner` | `staff` | `scanner` |
| accountant / manager | `admins.role` `accountant`, `manager` | `staff` | that role |
| admin / owner | `admins.role = superadmin` | `staff` | `superadmin` |
| viewer (read only) | `admins.role = viewer` | `staff` | `viewer` |
| driver / crew | `drivers` (role `driver`, `co-driver`, `conductor`, `host`) | `driver` | that role |

## Which carrier each role may use

| Carrier | Who | Notes |
|---|---|---|
| Session cookie (+ `X-CSRF-Token` on writes) | everyone, on the web pages and TWA apps | exactly today's sign-in rules (2FA, device limit, PIN gate…) |
| `Authorization: Bearer` (api_tokens) | customers + the roles in `Auth::otpDoorRoles()` | live today (login_password_free_on ON) that is agent, counter, scanner, operations, support, official, manager, accountant, superadmin **minus 2FA accounts and viewer**. Until Part 6 (security audit) superadmin / manager / accountant stay cookie + 2FA in practice: the office doors do not hand them app tokens unless password-free mode lets them through the OTP door. |
| `X-Driver-Token` | crew (`drivers`) | the driver app's own token; v2 `/driver/*` reads it unchanged |

A bearer request re-reads the account on every call (`is_active`, lock, role still an OTP-door role) before anything runs;
a deactivated agent's tokens die on their next request, and removing a device (`DELETE /me/devices/{id}` or the office
device page) ends every token bound to it at once.

## What each home shows (GET /home)

| Who | Gets | Never gets |
|---|---|---|
| customer | next departure, my upcoming tickets, offers | anything about other passengers |
| agent | own wallet (commission, cash, net), own today (commission, tickets, seats, sales), today's buses + free seats | company sales, other agents |
| counter | own drawer (open shift, expected cash), own today takings, today's buses | company sales |
| office (`dashboard.view`) | `today`: sales / tickets / buses running / active agents vs yesterday + to-do | — |
| other staff without `dashboard.view` | today's buses | company figures |
| driver | this phone's running trip, next stop, ETA | passengers outside `/driver/trip` |
