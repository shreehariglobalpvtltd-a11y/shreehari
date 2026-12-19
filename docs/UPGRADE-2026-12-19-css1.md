# css1 - 19 Dec 2026 - unused style rules taken out

On top of release-20261218-tk6. Only style files change (11 of 29 in assets/css/), plus includes/critical-home.css
(made again, as the p2c note asks) and the version stamps. No script, page, database or setting change.

**What.** 1,503 rules were removed that can never match anything: every selector of each one needs a class or id that
appears in no page, script or template of the site, and no code builds that name from pieces. Most were old screens and
an unused component set (`sg-*` in ds.css, 259 rules). The kept rules are byte-for-byte the same and in the same order
(the tool checks this). Any rule can be brought back from git history.

| | before | after |
|---|---|---|
| home stylesheets, minified | 1,021 KB | 863 KB |
| same, gzip | 215 KB | 187 KB |

**How it was checked.**
- `tests/speed/css-dead.py` finds the rules, `tests/speed/css-strip.py` removes them and checks the rest is unchanged.
- The same class names were searched on the live server's files and in the live database: no use.
- Two separate agents tried to find any way these names reach a page (built names, database, CDN libraries): none.
- Computed style of every element (and ::before / ::after) on 18 pages and states (home at 412 px and 1280 px, own
  seat + seat map, My Bookings, ticket, menu, track, travel info, help, refund, counter demo, pay, routine, join, agent
  sign-up, verify, admin door) before and after: the same, apart from changes seen between two runs of the OLD files too
  (running animations and the day's accent colour).

**Not done yet.** CSS is still far above the 60 KB goal. The next steps are rules that are overridden later in the
cascade, merging the files into one bundle, and loading the admin / tracking styles only where they are used.

**Back.** Deploy release-20261218-tk6 again.
