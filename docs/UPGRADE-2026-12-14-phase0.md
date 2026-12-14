# Upgrade 14 Dec 2026: Phase 0 (`release-20261214-p0`)

Base: `release-20261213-cb3b` `4713765d`. It was live on 14 Dec: md5 of 1475 served files, 0 differences, sw `shg-v363`.
No database migration. No settings changed on live. No message sent to anyone.

## What changes on the website (served files)

| File | Change |
|---|---|
| `includes/rolemenu.php` | `admin/chatbot.php` (SHG Sahayak menu, cb1 12 Dec) now has a hub (Messages), a tab and its name `SHG सहायक मेनु · Chatbot menu`. Before this, the 8-hub menu had no place for it. |
| `admin/_guard.php` | `.vc-actions` added to `admin_ai_link_bars()`. On a 360 px phone the 🤖 AI link now steps aside for the visiting-cards Download / Share bar instead of sitting on it. |
| 14 files + `sw.js` | Asset stamp `20261213a` -> `20261214a`, sw `shg-v363` -> `shg-v364`. `manifest.webmanifest` and `assets/css/premium3d.css` are brought up from `20261212a`; earlier bumps had left them behind. |

## What changes for developers only (not served)

- `.github/workflows/checks.yml`: a CI battery that builds `shari_test` from the repo alone (MariaDB 10.11 service):
  `tests/ci-setup.sh`, `tests/ci-fixtures.php`, `tests/ci/baseline/*` (schema, seed and the Aug-Oct upgrade files).
- Fixtures:
  - three confirmed counter sales on three numbers (today, +9 days, +10 days), each with a customer account;
  - the lazily-made tables;
  - agent1's profile;
  - `payments.match_hint/match_note`.
- One `php -S` per port the suites name, with 4 workers. Chrome is used for the 360 px check.
- Test isolation:
  - `e2e-booking` and `role-gates` read the configured DB;
  - `wa-cheapest` ages other suites' AiSensy rows and puts them back afterwards.
- Test assertions changed (each one is listed so the owner can review it):
  - `ot1-onetap` H11: the check now accepts `shg-v353` or later instead of only `v353-v359`. It failed on every release after v359.
  - `counter-mode-http`: the payout refusal is expected only when the team registry exists **and** `agent_payout_verify_required` is ON. That is the exact rule of `AgentWallet::payoutVerified()`. Both branches still assert in full.

## CI result

GitHub run 49222657288 (phase0 branch, before the AI-link fix): **292 passed, 9 failed**. The earlier runs were 264/37, then 253/48, 286/15 and 290/11.

The `u11-Y4` scan failure is fixed in this release. These remain, and they need an owner decision rather than a code fix:

| Suite | What it expects | What is true now |
|---|---|---|
| `wa87-e2e` | the WhatsApp ticket reply carries `pay.php?pnr=` | `wa_cod_pay_link_on` = 0 on live. Should a Nepal pay-at-boarding customer get the UPI link? |
| `u3-ticket-render` | the Rupaidiha-pickup PDF has one QR fewer than the plain one | both have 11 images. Depends on the ticket Nepal-office settings. |
| `wx1-c1` | the Nepal office card has a WhatsApp button | depends on the office data in the DB |
| `wx1-c2` | offices with their own number get no head-office button | depends on the office data in the DB |
| `u11-Y2-aioffers` | "offer Rajkot route ₹100 off" makes the assistant ask which route | it proposes instead |
| `ot1-onetap` H12 | pickup comes back as "Barauda" | the CI data renames it to "Baroda"; live uses "Vadodara" |
| `ticket-bot`, `mp1-login` | 1 fail each on GitHub | both pass locally; the GitHub log cuts off the failing line |

## How to test

```
php tests/asset-version-test.php      # 9/0
php tests/fx1-rolemenu-test.php       # 199/0
php tests/u11-Y4-comms-test.php       # the bottom-bar scan passes
php tests/run-all.php --http          # full battery (CI: ~9 min)
```

Manual checks:
1. As a super-admin, open Messages: "SHG सहायक मेनु" is listed.
2. On a 360 px phone, open Visiting cards: the 🤖 AI link does not cover Download / Share.

## Rollback

Deploy `release-20261213-cb3b` again with `bash /root/deploy-prod.sh release-20261214-p0 release-20261213-cb3b <new-name>`, or restore the pre-deploy backup that `deploy-prod.sh` makes in `/root/backups/`. No data to undo.

## Phase 0 findings (report only, nothing deleted)

- **Disk**: 60 G used of 96 G.

  | Location | Size | What it is |
  |---|---|---|
  | `/srv/shg-nav` | 29 G | valhalla 19 G, navdata 8.6 G, OSM pbf 2.1 G (Oct) |
  | `/root/backups` | 11 G | 214 pre-deploy copies of about 55 MB each since 12 Nov |
  | `/usr/share/ollama` | 6.4 G | |
  | docker | about 2.6 G | |
  | `public_html/backup` | 0.8 G | |

- **Backup**: the nightly dump at 02:15 works. The 13 Dec dump restored into a scratch DB in 231 s: 236/237 tables (`chatbot_agents` was created later), bookings 886 = 886, users 71 = 71. The scratch DB was dropped afterwards. **Off-site copy is OFF** (`backup_offsite_on` = 0).
- **Staging**: there is no staging web tree on the VPS (only the `shari_test` DB). A staging-vs-live file diff cannot be measured yet.
- **GitHub repo is PUBLIC**. No `config/config.php` was ever committed, but making the repo private is recommended.
- **`main`**: it has no common ancestor with live, so it cannot be fast-forwarded. The owner decides: force-update `main` to live (after a backup tag), or merge with `-s ours`. See `docs/BRANCHES.md`.
- 102 on/off switches differ between live and a repo-built DB. CI copies only the ones a test needs.
