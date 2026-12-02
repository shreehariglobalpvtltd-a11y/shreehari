# Staging server plan (av1, item g)

Status: **PLAN ONLY - waiting for the owner's yes.** Nothing in this file has been created:
no DNS record, no server folder, no database, no nginx change. Each step marked
**OWNER STEP** is done by hand on the VPS only after the owner approves it.

---

## छोटो सारांश (मालिकको लागि)

- **के हो?** `staging.shreehariglobal.in` = हाम्रो वेबसाइटको **अभ्यास गर्ने छुट्टै कपी**। नयाँ काम पहिले यहाँ चलाएर हेरिन्छ, ठीक भएपछि मात्र असली साइटमा जान्छ।
- **ग्राहकलाई केही जाँदैन।** स्टेजिङमा WhatsApp / SMS पठाउने बटन **बन्द** हुन्छ (`SHG_SEND_DISABLED`)। पठाउन खोजेको सन्देश लगमा "skipped" भनेर मात्र लेखिन्छ।
- **असली फोन नम्बर हुँदैन।** डाटाबेसको कपीमा सबै फोन नम्बर लुकाइन्छ (अन्तिम २ अंक मात्र रहन्छ), इमेल पनि नक्कली बनाइन्छ, सबै पासवर्ड / API key खाली गरिन्छ।
- **पैसा जाँदैन।** भुक्तानी (payment) बन्द वा ICICI को UAT (परीक्षण) मात्र।
- **बाहिरका मान्छेले देख्दैनन्।** पासवर्ड (basic auth) लाग्छ र Google मा देखिँदैन (noindex)।
- **तपाईंले गर्नुपर्ने:** यो योजना "हुन्छ" भन्नुहोस्। त्यसपछि DNS, सर्भर फोल्डर, nginx र certbot एक-एक गरेर तपाईंको अनुमतिमा मात्र बनाइन्छ।
- **स्टेजिङ नबनुन्जेल:** हाम्रो कम्प्युटरको `shari_test` डाटाबेसमा जाँच + असली साइटलाई "हेर्ने मात्र" (read-only) जाँच।

---

## 1. What staging is for

A second copy of the site on the same VPS, at `https://staging.shreehariglobal.in`, that:

- runs a release **before** it reaches the live webroot;
- can never message a real customer, take real money or touch the live database;
- is invisible to the public (password + noindex).

## 2. The send kill switch (already in the code, OFF on live)

`config.php` on staging carries:

```php
define('SHG_SEND_DISABLED', true);
```

When the constant is defined and `=== true`, the lowest-level HTTP senders return without
calling out, and log the send the same way the code already logs a held send:

| File | Guarded | What is written instead |
|---|---|---|
| `includes/notify.php` | `whatsapp()`, `whatsappTest()`, `sms()`, `smsTest()`, `payCtaSend()` (the Pay button), and the HTTP senders `whatsappTwilio`, `whatsappCloudApi`, `whatsappGupshup`, `smsSend`, `brevoSms` | one `message_logs` row, status `skipped`, error `SHG_SEND_DISABLED: ...` |
| `includes/wasend.php` | `process()` (outbox), `graph()`, `typing()` | outbox row `cancelled` + one `message_logs` row `skipped` |
| `includes/waauthotp.php` | `send()`, `graph()` (create / refresh / send) | result `success=false`, error `SHG_SEND_DISABLED: ...`, an `otp` log line |
| `whatsapp/aisensy.php` | `postNow()`, `request()` | a `SKIP` line in `logs/aisensy.log` + a `skipped` `msg_ledger` row |

`whatsapp_driver = click_to_chat` keeps working (it makes no HTTP call, only a wa.me link).
Live never defines the constant, so live behaves byte-for-byte as before.
Test: `tests/av1-send-kill-test.php` (one process without the constant, one with it).

**Not covered by the switch yet** (part 1 only touched the four files above): the Meta free
route in `includes/waroute.php` and `whatsapp/api.php` (`waGraphPost`), `whatsapp/gupshup.php`,
Facebook Messenger, WebPush, e-mail (Brevo / SMTP), the viaSocket bridge, and the Fonepay
Gmail watcher. On staging these are stopped by **blank credentials** (section 4) and by
emptied subscriber tables, which is why the database copy steps are not optional.

## 3. Server layout (OWNER STEP - create nothing until approved)

| Item | Live (today) | Staging (proposed) |
|---|---|---|
| Host name | `shreehariglobal.in` | `staging.shreehariglobal.in` (DNS A record to the same VPS IP) |
| Webroot | `/var/www/shreehariglobal.in/public_html` | `/var/www/staging.shreehariglobal.in/public_html` |
| Config | `config/config.php` (live) | its **own** `config/config.php`, never copied from live |
| Database | `shari` | `shari_staging` (own MySQL user, rights on `shari_staging` only) |
| PHP-FPM | live pool | same PHP 8.3; a separate pool is nicer but optional |
| Cron | live crontab | **none at first**; add single jobs by hand only when a test needs them |
| Logs | live `logs/` | the staging webroot's own `logs/` |

Staging `config/config.php` (written by hand on the VPS, never committed):

- `APP_ENV` = `'staging'`, `APP_DEBUG` = `false`
- `APP_URL` = `'https://staging.shreehariglobal.in'`
- a **new** `APP_KEY` (fresh random 32 bytes - never the live key, so a live cookie,
  signed link or encrypted setting is useless on staging and the other way round)
- DB name `shari_staging`, the staging DB user and its own password
- `define('SHG_SEND_DISABLED', true);`
- no Meta / AiSensy / Twilio / Gupshup / Brevo / ICICI production values in env or `.env`

## 4. The database copy `shari_staging` (OWNER STEP)

1. `mysqldump --single-transaction --routines shari > /root/staging/shari-YYYYMMDD.sql`
   (on the VPS; the dump never leaves the server).
2. `CREATE DATABASE shari_staging` and load the dump into it.
3. **Mask every phone number** with ONE mapping, so the same real number becomes the same fake
   number in every table (joins on phone keep working) and no two numbers collide (many phone
   columns are UNIQUE / PRIMARY: `users`, `drivers`, `user_profiles`, `staff_applications`,
   `wa_windows`, `mk_optin`, `wa_contacts`, `pos_customers` ...). Build
   `CREATE TABLE phone_map (real_digits VARCHAR(20) PRIMARY KEY, fake VARCHAR(20) UNIQUE)` from the
   DISTINCT digits of every phone column, give each a sequential fake
   `CONCAT('000', LPAD(seq, 7, '0'))` (a leading 000 is not a valid +91 / +977 mobile, so
   `intlDigits()` / `normalisePhone()` cannot turn it into a real number), then
   `UPDATE <table> t JOIN phone_map m ON m.real_digits = <digits of t.col> SET t.col = m.fake` for each
   column. Never use "last 2 digits" alone: only 100 values (duplicate-key errors) and `90000000xx`
   is a valid Indian mobile. Drop `phone_map` afterwards. Do it for every column
   the schema has; the list is taken from `information_schema` at copy time
   (`COLUMN_NAME LIKE '%phone%' OR LIKE '%mobile%' OR IN ('to_number','from_number')`), which
   today includes at least:
   `users.phone`, `user_profiles.phone / alt_phone / whatsapp_phone`, `admins.phone`,
   `admin_profiles.display_phone / public_phone`, `drivers.phone`, `staff_members.phone`,
   `staff_applications.phone / emergency_contact_phone`, `agent_applications.phone / phone_raw`,
   `bookings.contact_phone / alt_phone / emergency_phone`, `ticket_requests.contact_phone`,
   `offline_tickets.passenger_phone`, `parcels.sender_phone / receiver_phone`,
   `payments.payer_phone`, `payment_shares.payer_phone`, `pos_customers.mobile`,
   `pos_orders.customer_mobile`, `enquiries.phone`, `messages.phone`, `support_tickets.phone`,
   `counter_locations.phone / incharge_phone`, `company_locations.phone`, `routes.crew_phone`,
   `buses.public_phone`, `message_logs.to_number`, `msg_ledger.to_number`, `wa_outbox.to_number`,
   and every `wa_*`, `mk_*`, `ap_*`, `promo_push_*`, `friend_ref*` phone column
   (any passenger-level phone column in `booking_passengers`, if the live schema has one, too).
4. **Mask every e-mail**: `CONCAT('user', id, '@staging.invalid')` on `users.email`,
   `admins.email`, `bookings.contact_email`, `user_profiles.email`, `messages.email`,
   `support_tickets.email`, `staff_applications.email`, `agent_applications.email`, ...
5. **Blank every secret setting**: every `settings` row whose key matches
   `Settings::isSecretKey()` (`token|secret|password|_pass$|api_?key|_private$|private_key`)
   or `Logger::isSecretKey()` (words such as pass, secret, token, otp, pin, auth, cookie,
   signature, credential; `key` after api / secret / private / access / app / auth / signing /
   client / master) gets `svalue = ''`. Also blank, by name, anything that points at a real
   outside system even if the name does not look secret: the viaSocket webhook URL, the
   AiSensy project id / campaign list, Meta phone-number id / WABA id, Fonepay / bank mail
   box settings, Facebook page id.
6. **Switch settings for staging**:
   - `whatsapp_driver` = `click_to_chat`
   - `aisensy_auto_on` = `0`, `aisensy_mode` = `off`
   - `payment_gateway` = `''` (QR only) - or the ICICI **UAT** values only, never production
   - `bankmail_on` = `0`
   - `sms_enabled` = `0`
   - every `*_cron_*` / auto-send switch the owner lists = `0`
7. **Empty the tables that would reach a device**: `push_subscriptions`, `wa_windows`,
   `promo_push_optin`, `mk_optin`, `mk_recipients`, `wa_ticket_queue`, and set every
   `wa_outbox` row in `queued / sending / waiting` to `cancelled`.
8. Reset all staff passwords on staging to a staging-only value the owner keeps (live
   passwords must not work there), and delete `admin_sessions`, `trusted_devices`.

Steps 3-8 are one SQL file the owner reviews before it runs; it is run on `shari_staging`
only, never on `shari`. A refresh repeats 1-8.

## 5. nginx + certificate (separate OWNER STEP)

- A new server block for `staging.shreehariglobal.in`, root = the staging webroot, same PHP
  rules and deny rules as live (`deploy/nginx-add-deny-rules.sh` patterns).
- `add_header X-Robots-Tag "noindex, nofollow" always;` and a `robots.txt` with
  `Disallow: /` in the staging webroot.
- `auth_basic` on the whole host (one `htpasswd` file for the owner and the builders), so no
  customer or search engine ever lands there. Payment / WhatsApp webhooks are **not**
  registered for staging, so nothing outside needs to reach it.
- `certbot --nginx -d staging.shreehariglobal.in` after the DNS record answers.
- `nginx -t` then reload - **by the owner, by hand**. No deploy script ever reloads nginx.

## 6. How a release reaches staging first (described, no script written)

Same idea as `deploy/deploy-prod.sh`, with a different target:

1. The release branch is pushed to `/var/repos/shg.git` as today.
2. A staging deploy writes the release's web files into the **staging** webroot
   (`/var/www/staging.shreehariglobal.in/public_html`) - same drift guard, backup,
   `php -l`, `.deploytmp` + `mv`, md5 check - with `DB=shari_staging`.
   It never touches either `config/config.php`, never reloads nginx, never deploys
   `docs/` or `tests/`, and never writes anything under the live webroot.
3. Database files in the release are applied by hand to `shari_staging` first.
4. Smoke checks on staging: home 200, admin login 200, `/api/v2` sign-in, the test suites
   that can run there, and a look at `message_logs` - every row from the test period must be
   `skipped` with `SHG_SEND_DISABLED`.
5. Only then the owner says yes and the **same** release goes live with `deploy-prod.sh`
   as today.

## 7. Until staging exists

- All building and testing on a local checkout against `shari_test`
  (MariaDB `127.0.0.1:3307`, `config/config.local.php`), with the test hooks the senders
  already have and, where useful, `SHG_SEND_DISABLED` defined in the local config.
- On live only **read-only probes**: `GET` pages and API reads, `md5sum` of files, `SELECT`
  queries, log reading. No writes, no sends, no settings changes without the owner.

## 8. Owner checklist

- [ ] Yes to the plan
- [ ] DNS `staging` A record
- [ ] Staging webroot + its own `config.php` (with `SHG_SEND_DISABLED`)
- [ ] `shari_staging` + masking SQL reviewed and run
- [ ] nginx block + basic auth + noindex, `nginx -t`, reload by hand
- [ ] certbot
- [ ] First release deployed to staging, `message_logs` shows only `skipped`
