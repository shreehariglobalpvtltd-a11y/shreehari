# Branch inventory (read-only snapshot)

Generated 2026-12-13 from worktree `phase0-20261213`, after `git fetch origin` and `git fetch vps` (fetch only; nothing pushed, nothing deleted).

> **Update 14 Dec 2026 (read this first).** Live moved after this map was made: it is now
> **`release-20261213-cb3b` `4713765d`** (md5 check 14 Dec: 1475 served files, 0 differences, sw `shg-v363`; p0 moves it to `shg-v364` when deployed).
> cb2, cb2b and cb3 (the "heads-up" table below) are all ancestors of cb3b, so they are now MERGED-into-live,
> and `release-20261212-cb1` / `phase0-20261213` are history. Phase 0's own work is `release-20261214-p0`
> (cb3b + the CI/test commits + 2 small admin fixes). The counts and tables below are as of 13 Dec; the
> class of each branch only shifts by these 4-5 names. Nothing was deleted.

Live tip used for every check: **`d822b70e`** (release-20261212-cb1, verified live by md5 on 13 Dec 2026).

## Summary

- Refs scanned: origin 442, vps 776, local 407 = 1625 refs, **1063 distinct branch names**.
- Worktrees attached: 73 local branches are checked out in a worktree.
- **LIVE**: 3
- **UNMERGED-recent**: 9
- **STALE-unmerged**: 9
- **OTHER-LINEAGE**: 596
- **RELEASE-history**: 256
- **MERGED-into-live**: 190
- Same name, different sha on origin vs vps: **2**

Class rules: LIVE = tip is d822b70e. MERGED-into-live / RELEASE-history = tip is an ancestor of live (release-* names go to RELEASE-history). UNMERGED-recent = has commits not in live, last commit on/after 2026-11-29. STALE-unmerged = same but older. OTHER-LINEAGE = no merge-base with live, or merge-base older than 2026-10-01. A name present in several places takes the "worst" class of its copies.

## Heads-up: branches already ON TOP of live

These contain d822b70e plus newer commits (fast-forward of live). If any was deployed after the 13 Dec md5 check, live is no longer d822b70e - re-verify before using d822b70e as the base.

| branch | where | tip | date | ahead of live |
|---|---|---|---|---|
| `cb2-20261213` | vps local | local:6e136cb2, vps:b50597e8 | 2026-12-13 | 3 |
| `release-20261213-cb2` | origin vps | 75a77e62 | 2026-12-13 | 1 |
| `release-20261213-cb2b` | origin vps | b50597e8 | 2026-12-13 | 2 |
| `release-20261213-cb3` | origin | 6e136cb2 | 2026-12-13 | 3 |

## main / default branch

- **`main` does exist on origin** (`b9e8c75e`, last commit 2026-09-30: "feat: make agent code mandatory + display on in-app ticket views (#12)"). It is NOT on vps and there is no local `main` (local has an old `master` `c8ff3f07`, 2026-08-04).
- origin default branch = `codex/ai-company-manager-20260921` (`7d32fb6e`, 2026-11-02). vps HEAD points to no existing branch (`ls-remote --symref vps HEAD` is empty).
- Fast-forward default branch -> live possible? **no** (no common ancestor at all - live is rooted at `739f95ec` 2026-10-26; default branch has 136 commits not in live).
- Fast-forward origin/main -> live possible? **no** (merge-base date none).
- So making live the tip of `main` needs either (a) a force-update of `main` to d822b70e (old main/default history stays reachable only via a backup tag), or (b) a merge commit into main that keeps live's tree (`git merge -s ours` style) so it is a normal push. Owner decision; nothing was changed.

## Recommendation for owner (nothing deleted)

1. Treat `release-20261212-cb1` (= `phase0-20261213`) as the base, but first confirm whether `release-20261213-cb2/cb2b/cb3` were deployed after the md5 check (see heads-up above).
2. Safe to delete later (after a backup tag/bundle): the 190 MERGED-into-live branches - every commit is already in live.
3. Keep the 256 RELEASE-history branches as rollback points for now, or convert them to tags (`release/*`) and drop the branches; they are grouped by month below.
4. Review the 9 UNMERGED-recent branches one by one: each has work not in live (listed with subjects). Merge, re-do, or tag+delete.
5. STALE-unmerged (9) and OTHER-LINEAGE (596): archive as tags or a git bundle, then delete. The OTHER-LINEAGE set includes the GitHub default branch, `main`, `live` and `master`.
6. Resolve the origin-vs-vps name mismatches: vps is what deploys read, so a stale/different GitHub copy of the same name is confusing.
7. Do not delete a branch that has a worktree attached (column "wt") until that worktree is removed.

## Name mismatches: origin vs vps

| branch | origin | vps | class | note |
|---|---|---|---|---|
| `release-20261016-tm5` | b25cefcc 2026-10-16 | c3aeeba8 2026-10-16 | OTHER-LINEAGE | origin is ahead (vps behind) |
| `release-20261120-np12` | 8ee6afc0 2026-11-19 | 973281f9 2026-11-19 | RELEASE-history | origin is ahead (vps behind) |

## LIVE (3)

| branch | where | tip | last commit | ahead of live | merge-base | wt |
|---|---|---|---|---|---|---|
| `cb1-20261212` | vps local | d822b70e | 2026-12-12 | 0 | - |  |
| `phase0-20261213` | local | d822b70e | 2026-12-12 | 0 | - | yes |
| `release-20261212-cb1` | origin vps | d822b70e | 2026-12-12 | 0 | - |  |

## UNMERGED-recent (9)

| branch | where | tip | last commit | ahead of live | merge-base | wt | commits not in live (max 5) |
|---|---|---|---|---|---|---|---|
| `cb2-20261213` | vps local | local:6e136cb2, vps:b50597e8 | 2026-12-13 | 3 | 2026-12-12 | yes | cb3: SHG सहायक menu on WhatsApp with tap buttons / list<br>cb2b: admin agent import reads the website's own agent list<br>cb2: SHG Sahayak round 🚌 button, office agent list, reply sound, booking drop-off chart |
| `release-20261213-cb2` | origin vps | 75a77e62 | 2026-12-13 | 1 | 2026-12-12 |  | cb2: SHG Sahayak round 🚌 button, office agent list, reply sound, booking drop-off chart |
| `release-20261213-cb2b` | origin vps | b50597e8 | 2026-12-13 | 2 | 2026-12-12 |  | cb2b: admin agent import reads the website's own agent list<br>cb2: SHG Sahayak round 🚌 button, office agent list, reply sound, booking drop-off chart |
| `release-20261213-cb3` | origin | 6e136cb2 | 2026-12-13 | 3 | 2026-12-12 |  | cb3: SHG सहायक menu on WhatsApp with tap buttons / list<br>cb2b: admin agent import reads the website's own agent list<br>cb2: SHG Sahayak round 🚌 button, office agent list, reply sound, booking drop-off chart |
| `vc2-20261204` | vps local | 0aaee4b5 | 2026-12-04 | 1 | 2026-12-04 | yes | vc6: visiting cards - every card on screen in ONE ZIP (one click) |
| `aid1-pre-rebase-58a90789` | local | 58a90789 | 2026-12-01 | 2 | 2026-12-01 |  | aid1: sixth studio template - Filigree (engraved field parting round the photo)<br>aid1: Card Studio - five ID + visiting card template families from a photo and a name |
| `map1-20261201` | origin vps local | 2cdc9af8 | 2026-12-01 | 1 | 2026-12-01 | yes | map1: test renders the GPS centre + ?health=1 per role (owner / operations / agent) - same |
| `ops4-20261201` | vps local | 8ec5f889 | 2026-12-01 | 1 | 2026-12-01 | yes | ops4 test: delete the test departure by route + date + slot before the bus (no orphan row  |
| `otp1-20261130` | vps local | local:2686209e, vps:606954d0 | 2026-12-01 | 2 | 2026-12-01 | yes | (merge) Merge remote-tracking branch 'vps/release-20261202-wc1b' into otp1-20261130<br>(merge) Merge remote-tracking branch 'vps/release-20261202-wc1' into otp1-20261130 |

## STALE-unmerged (9)

| branch | where | tip | last commit | ahead of live | merge-base | wt | commits not in live (max 5) |
|---|---|---|---|---|---|---|---|
| `fx1-brand-20261126` | local | a9be7965 | 2026-11-26 | 1 | 2026-11-25 |  | fx1 brand: design tokens, self-hosted WOFF2 fonts, asset sources, np/hi/en glossary |
| `nepal-ops-20261119` | origin vps local | local:d8d183a0, origin:9e56198d, vps:9e56198d | 2026-11-20 | 1 | 2026-11-20 |  | fix(px3): km counted from Nana Chiloda, simpler bus routine page, refused WhatsApp tickets |
| `px3-wip` | local | d8d183a0 | 2026-11-20 | 1 | 2026-11-20 |  | fix(px3): km counted from Nana Chiloda, simpler bus routine page, refused WhatsApp tickets |
| `claude/ai-local-learn-live` | origin vps local | fdb85220 | 2026-11-01 | 2 | 2026-10-31 |  | facebook: the assistant answers our Page in Messenger, like WhatsApp<br>ai-learn: the VPS model drafts the nightly knowledge articles first |
| `claude/wa-qr-fb-bugs-idc10-20261031` | origin local | 2dc368e0 | 2026-11-01 | 6 | 2026-10-31 |  | routine: bring back "कुन दिन कुन बस" (Bus Routine) on this release<br>login: PIN + Android-style pattern quick unlock for staff, agents, office<br>messenger: reuse the WhatsApp keys of the same Meta app; track config/<br>messenger: Facebook Messenger webhook on the shared AI bot<br>settings: add masked Meta Messenger credential fields |
| `admin-nov1-20261030` | local | 3f647441 | 2026-10-30 | 2 | 2026-10-30 |  | admin: eight department cards on the dashboard, recent tickets first; register Verify take<br>admin: office chat opens again — load staffmsg.php where the page uses it |
| `agentform-old-20261030` | local | 86375288 | 2026-10-30 | 3 | 2026-10-30 |  | WIP af1 (2): stopped parallel build on the sc2 forms — superseded by the AgentPro pivot, k<br>cards: download the filled A4 form next to the ID and visiting card (admin + team portal)<br>WIP af1: interrupted parallel build (office form, self form, OCR training, cards, admin co |
| `claude/ai-system-prompt-opus55-9e1e66` | local | 545342da | 2026-10-30 | 1 | 2026-10-29 |  | nginx deny rules: /uploads/agents-kyc/ joins the block; an old block is removed by its sha |
| `ai-master-20261029` | origin vps | 545342da | 2026-10-30 | 1 | 2026-10-29 |  | nginx deny rules: /uploads/agents-kyc/ joins the block; an old block is removed by its sha |

## OTHER-LINEAGE (596)

All 596 have NO common history with live: live's history starts at root commit `739f95ec` (2026-10-26, "Private checkpoint of recovered live source..."), so everything built on the older lineage (incl. origin `main`, `live`, the default branch, local `master`) can never fast-forward to live. Every branch is listed individually inside the collapsed month blocks (by last-commit month).

| month | branches | no merge-base | on origin | on vps | local | with worktree |
|---|---|---|---|---|---|---|
| 2026-12 | 1 | 1 | 1 | 0 | 0 | 0 |
| 2026-11 | 20 | 20 | 1 | 0 | 19 | 0 |
| 2026-10 | 493 | 493 | 146 | 375 | 150 | 4 |
| 2026-09 | 60 | 60 | 19 | 0 | 41 | 0 |
| 2026-08 | 22 | 22 | 0 | 0 | 22 | 0 |

<details><summary>2026-12: 1 branches</summary>

| branch | where | tip | last commit | ahead of live | merge-base | wt |
|---|---|---|---|---|---|---|
| `shari/bold-goodall-bdn6d7` | origin | 1f69bea9 | 2026-12-02 | 238 | none |  |

</details>

<details><summary>2026-11: 20 branches</summary>

| branch | where | tip | last commit | ahead of live | merge-base | wt |
|---|---|---|---|---|---|---|
| `claude/bus-ticket-booking-d434e6` | local | e9059566 | 2026-11-05 | 137 | none |  |
| `worktree-wf_4358371b-9fd-6` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `worktree-wf_4358371b-9fd-5` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `worktree-wf_4358371b-9fd-4` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `worktree-wf_4358371b-9fd-3` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `worktree-wf_4358371b-9fd-2` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `worktree-wf_4358371b-9fd-1` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `shari/youthful-nightingale-4b6750` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `shari/wizardly-bhabha-697975` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `shari/nifty-pare-c42ed1` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `shari/nervous-hermann-17aa14` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `shari/interesting-dewdney-e54a11` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `shari/great-saha-3c8c90` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `shari/competent-elgamal-b395d6` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `shari/busy-curran-90b0ff` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `codex/ai-company-manager-20260921` | origin | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `claude/shreehariglobal-bus-ops-f27d63` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `claude/shreehari-location-system-2257b2` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `claude/shree-hari-global-upgrade-67f2ad` | local | 7d32fb6e | 2026-11-02 | 136 | none |  |
| `claude/whatsapp-api-integration-bdc382` | local | 2f1cf5a2 | 2026-11-01 | 135 | none |  |

</details>

<details><summary>2026-10: 493 branches</summary>

| branch | where | tip | last commit | ahead of live | merge-base | wt |
|---|---|---|---|---|---|---|
| `recovery/agent-erp-phase0-20261028` | origin | f28167cf | 2026-10-27 | 708 | none |  |
| `codex/live-release-20261027` | origin vps | 26753cd8 | 2026-10-27 | 717 | none |  |
| `codex/ceo-command-center-20261026` | origin | 445dfd1e | 2026-10-27 | 718 | none |  |
| `production-booking-upgrade` | vps local | local:2de6e507, vps:4beb2042 | 2026-10-26 | 207 | none | yes |
| `codex/platform-release-safety-20261026` | origin vps | b38d01a8 | 2026-10-26 | 715 | none |  |
| `unified-team-20261025` | vps | 243411a6 | 2026-10-25 | 707 | none |  |
| `team-manager-20261025` | vps | 291feeef | 2026-10-25 | 690 | none |  |
| `release-20261025-unified4` | origin vps | 243411a6 | 2026-10-25 | 707 | none |  |
| `release-20261025-unified3` | origin vps | 6effa5eb | 2026-10-25 | 706 | none |  |
| `release-20261025-unified2` | origin vps | 1e4d9ac5 | 2026-10-25 | 705 | none |  |
| `release-20261025-unified1` | origin vps | fba82914 | 2026-10-25 | 702 | none |  |
| `release-20261025-team2` | origin vps | 291feeef | 2026-10-25 | 690 | none |  |
| `release-20261025-team1` | origin vps | 22f30439 | 2026-10-25 | 689 | none |  |
| `release-20261025-gps6` | origin vps | f1fb55d6 | 2026-10-25 | 688 | none |  |
| `release-20261025-gps5` | origin vps | 0017b9a4 | 2026-10-25 | 687 | none |  |
| `release-20261025-gps4` | origin vps | 1b1a3432 | 2026-10-25 | 686 | none |  |
| `release-20261025-gps3` | origin vps | 18b950ea | 2026-10-25 | 685 | none |  |
| `release-20261025-gps2` | origin vps | 82570e8e | 2026-10-25 | 684 | none |  |
| `release-20261025-gps1` | origin vps | 396b12ff | 2026-10-25 | 683 | none |  |
| `gravity-team-snapshot-v2-20261025` | vps | c44f8624 | 2026-10-25 | 693 | none |  |
| `gravity-team-snapshot-20261025` | vps | bd212469 | 2026-10-25 | 692 | none |  |
| `gps-live-20261025` | origin vps | f1fb55d6 | 2026-10-25 | 688 | none |  |
| `wa-tpl-on-sa1` | local | e09ae97c | 2026-10-24 | 677 | none |  |
| `wa-tpl-20261024` | vps | e09ae97c | 2026-10-24 | 677 | none |  |
| `release-20261024-ic2` | origin vps | 96090412 | 2026-10-24 | 682 | none |  |
| `release-20261024-ic1` | origin vps | 3563a55d | 2026-10-24 | 681 | none |  |
| `release-20261024-fo3` | origin vps | b4ccc1c7 | 2026-10-24 | 679 | none |  |
| `release-20261024-fo2` | origin vps | 439d0ce0 | 2026-10-24 | 678 | none |  |
| `release-20261024-fo1` | origin vps | e4650f69 | 2026-10-24 | 677 | none |  |
| `release-20261024-ai1` | origin vps | 07256daf | 2026-10-24 | 680 | none |  |
| `live` | origin | f1f62e5a | 2026-10-24 | 150 | none |  |
| `forms-optional-20261024` | origin vps | b4ccc1c7 | 2026-10-24 | 679 | none |  |
| `claude/interactive-pdf-form-system-7bd71d` | origin local | 1ce9fae9 | 2026-10-24 | 676 | none | yes |
| `claude/claude-md-setup-6eacd7` | local | 5a472cb8 | 2026-10-24 | 135 | none |  |
| `claude/artifact-link-reference-8fc2d5` | origin local | local:f1f62e5a, origin:39d09d25 | 2026-10-24 | 150 | none |  |
| `automatic-cards-20261024` | origin vps | 96090412 | 2026-10-24 | 682 | none |  |
| `ai-intake-20261024` | origin vps | 07256daf | 2026-10-24 | 680 | none |  |
| `teamreg-20261023` | vps | 127d8136 | 2026-10-23 | 675 | none |  |
| `super-20261023` | vps | 17c195f4 | 2026-10-23 | 658 | none |  |
| `staff-a4-on-tr1` | local | a890d42b | 2026-10-23 | 676 | none |  |
| `staff-a4-20261023` | vps | a890d42b | 2026-10-23 | 676 | none |  |
| `release-20261023-tr1` | vps | 127d8136 | 2026-10-23 | 675 | none |  |
| `release-20261023-st11` | origin vps | 17c195f4 | 2026-10-23 | 658 | none |  |
| `release-20261023-st10` | origin vps | c1316cad | 2026-10-23 | 657 | none |  |
| `release-20261023-sa1` | origin vps | a890d42b | 2026-10-23 | 676 | none |  |
| `release-20261023-og5` | origin vps | 15c8d4ca | 2026-10-23 | 665 | none |  |
| `release-20261023-og4` | origin vps | 28ae4830 | 2026-10-23 | 664 | none |  |
| `release-20261023-og3` | origin vps | b0dd265b | 2026-10-23 | 663 | none |  |
| `release-20261023-og2` | origin vps | c52d8386 | 2026-10-23 | 662 | none |  |
| `release-20261023-og1` | origin vps | 8af0f819 | 2026-10-23 | 661 | none |  |
| `release-20261023-na1` | origin vps | 2683fd43 | 2026-10-23 | 656 | none |  |
| `release-20261023-hy1` | origin vps | 0a50619c | 2026-10-23 | 659 | none |  |
| `release-20261023-dz4` | origin vps | fcb31a88 | 2026-10-23 | 670 | none |  |
| `release-20261023-dz3` | origin vps | f8aafa4f | 2026-10-23 | 669 | none |  |
| `release-20261023-dz2` | origin vps | 708bfd51 | 2026-10-23 | 668 | none |  |
| `release-20261023-dz1` | origin vps | 86452044 | 2026-10-23 | 667 | none |  |
| `release-20261023-di1` | origin vps | 984e93e2 | 2026-10-23 | 660 | none |  |
| `release-20261023-df1` | vps | 18663bd5 | 2026-10-23 | 666 | none |  |
| `release-20261023-co1` | origin vps | bc52e2ec | 2026-10-23 | 674 | none |  |
| `portal-20261022` | vps local | local:c1316cad, vps:5e9588b0 | 2026-10-23 | 657 | none |  |
| `offerguard-20261023` | vps local | 15c8d4ca | 2026-10-23 | 665 | none |  |
| `navai-20261023` | vps | 2683fd43 | 2026-10-23 | 656 | none |  |
| `formsfix-20261023` | vps | c1316cad | 2026-10-23 | 657 | none |  |
| `forms6-20261023` | vps | 18663bd5 | 2026-10-23 | 666 | none |  |
| `forms5-20261023` | vps local | 0a50619c | 2026-10-23 | 659 | none |  |
| `docread-20261023` | vps local | fcb31a88 | 2026-10-23 | 670 | none |  |
| `digital-id-20261023` | vps | 984e93e2 | 2026-10-23 | 660 | none |  |
| `core-20261023` | vps | bc52e2ec | 2026-10-23 | 674 | none |  |
| `claude/staff-onboarding-directory-71a27b` | local | 17c195f4 | 2026-10-23 | 658 | none |  |
| `claude/staff-application-form-redesign-6e3e4d` | local | 9e745f1f | 2026-10-23 | 671 | none |  |
| `claude/shrehari-customer-form-template-7434fc` | origin local | 57cc5db2 | 2026-10-23 | 135 | none |  |
| `claude/shreehariglobal-digitalization-8e0c75` | local | fcb31a88 | 2026-10-23 | 670 | none |  |
| `claude/shreehari-nav-advanced-ab7c83` | local | 2683fd43 | 2026-10-23 | 656 | none |  |
| `claude/shreehari-global-website-206044` | local | 984e93e2 | 2026-10-23 | 660 | none |  |
| `claude/shreehari-agreement-kyc-system-019d81` | local | c1316cad | 2026-10-23 | 657 | none |  |
| `claude/shree-hari-digital-identity-7527a6` | origin local | 984e93e2 | 2026-10-23 | 660 | none |  |
| `claude/mero-shreehariglobal-core-c3b2c9` | local | bc52e2ec | 2026-10-23 | 674 | none |  |
| `claude/digital-form-refinement-8145b4` | local | 18663bd5 | 2026-10-23 | 666 | none |  |
| `claude/agent-staff-registration-system-57907d` | local | bc52e2ec | 2026-10-23 | 674 | none |  |
| `claude/agent-staff-registration-system-4269e4` | local | bc52e2ec | 2026-10-23 | 674 | none |  |
| `claude/agent-staff-registration-system-048f92` | local | 127d8136 | 2026-10-23 | 675 | none |  |
| `archive/staff-onboarding-directory-71a27b` | local | 17c195f4 | 2026-10-23 | 658 | none |  |
| `archive/google-maps-nav-reverse-engineer-d476d8` | local | c1316cad | 2026-10-23 | 657 | none |  |
| `archive/agent-staff-registration-system-57907d` | local | bc52e2ec | 2026-10-23 | 674 | none |  |
| `wadirect-20261022` | vps | c7b75415 | 2026-10-22 | 620 | none |  |
| `staff3-20261022` | vps | 153e71dd | 2026-10-22 | 618 | none |  |
| `staff2-20261022` | vps | b34a6fe1 | 2026-10-22 | 616 | none |  |
| `staff-20261022` | vps | d3a22a47 | 2026-10-22 | 609 | none |  |
| `secfix-20261022` | vps | d4a1d990 | 2026-10-22 | 637 | none |  |
| `release-20261022-st9` | origin vps | 66011e08 | 2026-10-22 | 653 | none |  |
| `release-20261022-st8` | origin vps | fc4c71c3 | 2026-10-22 | 650 | none |  |
| `release-20261022-st7` | origin vps | 9215efaf | 2026-10-22 | 648 | none |  |
| `release-20261022-st6` | origin vps | 47712844 | 2026-10-22 | 647 | none |  |
| `release-20261022-st5` | origin vps | d4a1d990 | 2026-10-22 | 637 | none |  |
| `release-20261022-st4` | origin vps | c7b75415 | 2026-10-22 | 620 | none |  |
| `release-20261022-st3` | origin vps | 153e71dd | 2026-10-22 | 618 | none |  |
| `release-20261022-st2` | origin vps | b34a6fe1 | 2026-10-22 | 616 | none |  |
| `release-20261022-st1` | origin vps | d3a22a47 | 2026-10-22 | 609 | none |  |
| `release-20261022-pt9` | origin vps | bfe4bfd1 | 2026-10-22 | 639 | none |  |
| `release-20261022-pt8` | origin vps | fc982eb3 | 2026-10-22 | 629 | none |  |
| `release-20261022-pt7` | origin vps | 1e6d89d4 | 2026-10-22 | 628 | none |  |
| `release-20261022-pt6` | origin vps | a8f14b51 | 2026-10-22 | 627 | none |  |
| `release-20261022-pt5` | origin vps | 7a45a811 | 2026-10-22 | 626 | none |  |
| `release-20261022-pt4` | origin vps | 49dc2b93 | 2026-10-22 | 625 | none |  |
| `release-20261022-pt3` | origin vps | 97f0f1eb | 2026-10-22 | 624 | none |  |
| `release-20261022-pt2` | origin vps | d904b342 | 2026-10-22 | 623 | none |  |
| `release-20261022-pt10` | origin vps | 5e9588b0 | 2026-10-22 | 652 | none |  |
| `release-20261022-pt1` | origin vps | 5c11dbb3 | 2026-10-22 | 622 | none |  |
| `release-20261022-ny2` | origin vps | 8c2310b6 | 2026-10-22 | 621 | none |  |
| `release-20261022-ny1` | origin vps | b526affb | 2026-10-22 | 617 | none |  |
| `release-20261022-nm5` | origin vps | 1a57a1ae | 2026-10-22 | 610 | none |  |
| `release-20261022-nm4` | origin vps | 7ae825da | 2026-10-22 | 601 | none |  |
| `release-20261022-nm3` | origin vps | d9f48583 | 2026-10-22 | 600 | none |  |
| `release-20261022-nm2` | origin vps | 740b6aeb | 2026-10-22 | 599 | none |  |
| `release-20261022-nm1menu` | vps | 5e1fbd57 | 2026-10-22 | 619 | none |  |
| `release-20261022-nm1` | origin vps | 8ec2ae77 | 2026-10-22 | 598 | none |  |
| `release-20261022-nl8` | origin vps | ef54e9d8 | 2026-10-22 | 597 | none |  |
| `release-20261022-nl7` | origin vps | 6f87e7ba | 2026-10-22 | 595 | none |  |
| `release-20261022-nl6` | origin vps | 9c6b346b | 2026-10-22 | 594 | none |  |
| `release-20261022-nl5` | origin vps | 70ca7abd | 2026-10-22 | 593 | none |  |
| `release-20261022-nl4` | origin vps | b8ae0b9f | 2026-10-22 | 592 | none |  |
| `release-20261022-nl3` | origin vps | 85471926 | 2026-10-22 | 591 | none |  |
| `release-20261022-nl2` | origin vps | 2b1be20b | 2026-10-22 | 590 | none |  |
| `release-20261022-nl1` | origin vps | 39405450 | 2026-10-22 | 589 | none |  |
| `release-20261022-nb6` | origin vps | 7401fbe0 | 2026-10-22 | 588 | none |  |
| `release-20261022-nb5` | origin vps | 027d989e | 2026-10-22 | 587 | none |  |
| `release-20261022-nb4` | origin vps | 0431569c | 2026-10-22 | 582 | none |  |
| `release-20261022-nb3` | origin vps | d16f5baf | 2026-10-22 | 581 | none |  |
| `release-20261022-nb2` | origin vps | ae4fe958 | 2026-10-22 | 580 | none |  |
| `release-20261022-na3` | origin vps | ff199af9 | 2026-10-22 | 613 | none |  |
| `release-20261022-na2` | origin vps | 131f0f10 | 2026-10-22 | 612 | none |  |
| `release-20261022-na1` | origin vps | 26654d3a | 2026-10-22 | 611 | none |  |
| `release-20261022-mn3` | origin vps | d33fc003 | 2026-10-22 | 651 | none |  |
| `release-20261022-mn2` | origin vps | fda2a1f3 | 2026-10-22 | 649 | none |  |
| `release-20261022-mn1` | origin vps | 299802c5 | 2026-10-22 | 643 | none |  |
| `release-20261022-am4` | origin vps | 0f57a83c | 2026-10-22 | 638 | none |  |
| `release-20261022-am3` | origin vps | b789e930 | 2026-10-22 | 632 | none |  |
| `release-20261022-am2` | vps | 4cb8a2fe | 2026-10-22 | 631 | none |  |
| `release-20261022-am1` | vps | a1517459 | 2026-10-22 | 630 | none |  |
| `release-20261022-ak2` | origin vps | 0de3b6f0 | 2026-10-22 | 655 | none |  |
| `release-20261022-ak1` | origin vps | fda472e1 | 2026-10-22 | 654 | none |  |
| `release-20261022-ai2` | vps | 2367244a | 2026-10-22 | 581 | none |  |
| `release-20261022-ai1` | vps | 56f444a2 | 2026-10-22 | 580 | none |  |
| `pwstamp-20261022` | vps | 47712844 | 2026-10-22 | 647 | none |  |
| `navmerge2-20261022` | vps local | 8c2310b6 | 2026-10-22 | 621 | none |  |
| `navmerge-20261022` | local | 690f2ff2 | 2026-10-22 | 586 | none |  |
| `navmenu-20261022` | vps local | 5e1fbd57 | 2026-10-22 | 619 | none |  |
| `navguide-beta-20261021` | vps local | 0431569c | 2026-10-22 | 582 | none |  |
| `navai3-20261022` | vps local | 6a3372b7 | 2026-10-22 | 596 | none |  |
| `navai2-20261022` | vps local | 2367244a | 2026-10-22 | 581 | none |  |
| `navai1-20261022` | vps local | 56f444a2 | 2026-10-22 | 580 | none |  |
| `mapnav3-20261022` | vps | d33fc003 | 2026-10-22 | 651 | none |  |
| `mapnav2-20261022` | vps | fda2a1f3 | 2026-10-22 | 649 | none |  |
| `mapnav-20261022` | vps | 299802c5 | 2026-10-22 | 643 | none |  |
| `live-merge-20261022b` | vps | 690f2ff2 | 2026-10-22 | 586 | none |  |
| `live-merge-20261022` | vps | 3b46acc1 | 2026-10-22 | 585 | none |  |
| `forms4-20261022` | vps | 66011e08 | 2026-10-22 | 653 | none |  |
| `forms3-20261022` | vps | fc4c71c3 | 2026-10-22 | 650 | none |  |
| `claude/shreeharigloba-ai-map-features-e5cc65` | local | d33fc003 | 2026-10-22 | 651 | none |  |
| `claude/s-hari-map-navigation-f60701` | local | d33fc003 | 2026-10-22 | 651 | none |  |
| `claude/india-nepal-navigation-system-72bc6e` | local | fc4c71c3 | 2026-10-22 | 650 | none |  |
| `aimap-20261022` | vps | 0f57a83c | 2026-10-22 | 638 | none |  |
| `agrkyc2-20261022` | vps | 0de3b6f0 | 2026-10-22 | 655 | none |  |
| `agrkyc-20261022` | vps | fda472e1 | 2026-10-22 | 654 | none |  |
| `a4forms-20261022` | vps | 9215efaf | 2026-10-22 | 648 | none |  |
| `release-20261021-nv4` | origin vps | 12262612 | 2026-10-21 | 578 | none |  |
| `release-20261021-nv3` | origin vps | eb1b631c | 2026-10-21 | 577 | none |  |
| `release-20261021-nv2` | origin vps | a3327b11 | 2026-10-21 | 576 | none |  |
| `release-20261021-nv1` | origin vps | 38989975 | 2026-10-21 | 574 | none |  |
| `release-20261021-nb1` | origin vps | 8e4e643a | 2026-10-21 | 579 | none |  |
| `navvoice2-20261021` | local | 6d679e28 | 2026-10-21 | 579 | none |  |
| `navvoice-20261021` | vps | a3327b11 | 2026-10-21 | 576 | none |  |
| `navmobile-20261021` | vps local | 12262612 | 2026-10-21 | 578 | none |  |
| `navigate-20261021` | vps local | local:a3327b11, vps:38989975 | 2026-10-21 | 576 | none |  |
| `navfinal-20261021` | vps local | eb1b631c | 2026-10-21 | 577 | none |  |
| `claude/shari-nav-india-nepal-b8e8c7` | local | 12262612 | 2026-10-21 | 578 | none |  |
| `claude/rea-mcp-mobile-optimization-ae5a2f` | local | eb1b631c | 2026-10-21 | 577 | none |  |
| `claude/elegant-ritchie-30c1ca` | local | a3327b11 | 2026-10-21 | 576 | none |  |
| `release-20261020-ob2` | origin vps | 2d0d0bc4 | 2026-10-20 | 573 | none |  |
| `release-20261020-ob1` | origin vps | 1ac326eb | 2026-10-20 | 572 | none |  |
| `release-20261020-ne1` | origin vps | 496c7f72 | 2026-10-20 | 571 | none |  |
| `release-20261020-nd1` | origin vps | f5afa8c4 | 2026-10-20 | 570 | none |  |
| `release-20261020-lt2` | origin vps | 882279c1 | 2026-10-20 | 568 | none |  |
| `release-20261020-lt1` | origin vps | 977720ca | 2026-10-20 | 567 | none |  |
| `onboard-wa-20261020` | origin vps local | 2d0d0bc4 | 2026-10-20 | 573 | none |  |
| `onboard-20261020` | vps | 1ac326eb | 2026-10-20 | 572 | none |  |
| `navengine-20261020` | vps local | 496c7f72 | 2026-10-20 | 571 | none |  |
| `navdrive-20261020` | vps | f5afa8c4 | 2026-10-20 | 570 | none |  |
| `livetrack2-20261020` | vps | 882279c1 | 2026-10-20 | 568 | none |  |
| `livetrack-20261020` | vps | 977720ca | 2026-10-20 | 567 | none |  |
| `claude/suspicious-elbakyan-accc1f` | local | 882279c1 | 2026-10-20 | 568 | none |  |
| `claude/shreehari-bus-tracking-plan-6c4e6a` | local | f5afa8c4 | 2026-10-20 | 570 | none |  |
| `claude/google-maps-nav-reverse-engineer-d476d8` | local | 2d0d0bc4 | 2026-10-20 | 573 | none |  |
| `claude/cool-cannon-4fa2aa` | local | 1ac326eb | 2026-10-20 | 572 | none |  |
| `wheels-20261019` | vps | f89c501e | 2026-10-19 | 566 | none |  |
| `release-20261019-w3` | origin vps | f89c501e | 2026-10-19 | 566 | none |  |
| `claude/bus-wheel-animation-fix-38886d` | local | f89c501e | 2026-10-19 | 566 | none |  |
| `release-20261019-w2` | origin vps | 3bc29e1b | 2026-10-18 | 564 | none |  |
| `release-20261019-w1` | origin vps | cb2e2e7b | 2026-10-18 | 563 | none |  |
| `claude/shari-global-polish-8c8dea` | origin local | ee0d4c8c | 2026-10-18 | 565 | none |  |
| `claude/app-performance-premium-cee4e2` | local | aa8d739d | 2026-10-18 | 135 | none |  |
| `agents-web2-20261019` | vps | 3bc29e1b | 2026-10-18 | 564 | none |  |
| `agents-web-20261019` | vps local | local:3bc29e1b, vps:cb2e2e7b | 2026-10-18 | 564 | none |  |
| `ticket-premium-20261017` | vps | 5d46e175 | 2026-10-17 | 551 | none |  |
| `release-20261018-a3` | origin vps | 1b9172ea | 2026-10-17 | 561 | none |  |
| `release-20261018-a2` | vps | 34c51cf9 | 2026-10-17 | 560 | none |  |
| `release-20261018-a1` | origin vps | 1e1afb7a | 2026-10-17 | 559 | none |  |
| `release-20261017-p3o` | origin vps | 7e1f0edf | 2026-10-17 | 558 | none |  |
| `release-20261017-p3n` | origin vps | 6d70fd84 | 2026-10-17 | 557 | none |  |
| `release-20261017-p3m` | origin vps | 17902ba6 | 2026-10-17 | 556 | none |  |
| `release-20261017-p3l` | origin vps | bfe6c8fd | 2026-10-17 | 555 | none |  |
| `release-20261017-p3k` | origin vps | 76eab8ee | 2026-10-17 | 554 | none |  |
| `release-20261017-p3j` | origin vps | 66ee8c9f | 2026-10-17 | 553 | none |  |
| `release-20261017-p3i` | origin vps | 3b5e79b5 | 2026-10-17 | 552 | none |  |
| `release-20261017-p3h` | origin vps | 5d46e175 | 2026-10-17 | 551 | none |  |
| `release-20261017-p3g` | origin vps | 164ead95 | 2026-10-17 | 550 | none |  |
| `release-20261017-p3f` | origin vps | 560d74a5 | 2026-10-17 | 549 | none |  |
| `release-20261017-p3e` | origin vps | 287d02bb | 2026-10-17 | 548 | none |  |
| `release-20261017-p3d` | origin vps | fdfa8c26 | 2026-10-17 | 547 | none |  |
| `premium3d-20261017` | vps | 66ee8c9f | 2026-10-17 | 553 | none |  |
| `liquid3-20261017` | vps | 7e1f0edf | 2026-10-17 | 558 | none |  |
| `liquid2-20261017` | vps | 6d70fd84 | 2026-10-17 | 557 | none |  |
| `liquid-20261017` | vps | 17902ba6 | 2026-10-17 | 556 | none |  |
| `hyperos-20261017` | vps | bfe6c8fd | 2026-10-17 | 555 | none |  |
| `docverify2-20261018` | vps | 1b9172ea | 2026-10-17 | 561 | none |  |
| `docverify-20261018` | vps | 34c51cf9 | 2026-10-17 | 560 | none |  |
| `claude/yesmas-agent-haru-form-f7ba1d` | local | 1b9172ea | 2026-10-17 | 561 | none |  |
| `claude/ticket-premium-redesign` | local | 5d46e175 | 2026-10-17 | 551 | none |  |
| `claude/shreehariglobal-design-improvements-0b9bee` | local | 1e1afb7a | 2026-10-17 | 559 | none |  |
| `claude/shreehari-premium-3d-ui-fef139` | local | 66ee8c9f | 2026-10-17 | 553 | none |  |
| `claude/shg-12d-hyper-os-548718` | local | bfe6c8fd | 2026-10-17 | 555 | none |  |
| `claude/agreement-form-verification-d1e77b` | local | 1b9172ea | 2026-10-17 | 561 | none |  |
| `agents-20261018` | vps | 1e1afb7a | 2026-10-17 | 559 | none |  |
| `wa-form-publish-20261016` | origin vps | 7ff1c497 | 2026-10-16 | 533 | none |  |
| `wa-form-deploy-docs-20261016` | vps | 7810f252 | 2026-10-16 | 549 | none |  |
| `wa-flow-cron-20261016` | vps | c1742457 | 2026-10-16 | 546 | none |  |
| `unified-booking-20261016` | vps | a9e26666 | 2026-10-16 | 530 | none |  |
| `ui-polish-20261016` | vps | 07a56acf | 2026-10-16 | 544 | none |  |
| `release-20261016-w1` | origin vps | 7810f252 | 2026-10-16 | 549 | none |  |
| `release-20261016-ui3` | origin vps | c1742457 | 2026-10-16 | 546 | none |  |
| `release-20261016-ui2` | vps | c0591b99 | 2026-10-16 | 545 | none |  |
| `release-20261016-ui1` | origin vps | 07a56acf | 2026-10-16 | 544 | none |  |
| `release-20261016-u1` | vps | a9e26666 | 2026-10-16 | 530 | none |  |
| `release-20261016-tm5` | origin vps local | local:c3aeeba8, origin:b25cefcc, vps:c3aeeba8 | 2026-10-16 | 544 | none |  |
| `release-20261016-tm4` | origin vps | 2cd55159 | 2026-10-16 | 535 | none |  |
| `release-20261016-tm3` | origin vps local | local:7ff1c497, origin:dbc396d5, vps:dbc396d5 | 2026-10-16 | 534 | none |  |
| `release-20261016-tm2` | origin vps | 0e366fbe | 2026-10-16 | 532 | none |  |
| `release-20261016-tm1` | vps | f50a54b0 | 2026-10-16 | 531 | none |  |
| `release-20261016-q2r` | vps | 31d201e6 | 2026-10-16 | 527 | none |  |
| `reconcile-logo-tm-20261016` | vps local | 2cd55159 | 2026-10-16 | 535 | none |  |
| `logo-tm-20261016` | vps local | 0e366fbe | 2026-10-16 | 532 | none |  |
| `live-logo-tm-images-20261016` | vps local | 7957ed8a | 2026-10-16 | 533 | none |  |
| `live-logo-20261016c` | vps local | 0b8f4c2a | 2026-10-16 | 528 | none |  |
| `lists-logo-20261016` | vps local | 31d201e6 | 2026-10-16 | 527 | none |  |
| `home-anim-guard-pr25-20261016` | vps | a75267b8 | 2026-10-16 | 543 | none |  |
| `home-anim-guard-20261016` | local | ead4d9f0 | 2026-10-16 | 543 | none |  |
| `deploy-md-20261016` | vps | 891db430 | 2026-10-16 | 544 | none |  |
| `claude/three-booking-systems-integration-58454f` | local | a9e26666 | 2026-10-16 | 530 | none |  |
| `claude/shreehariglobal-network-bugs-a93873` | origin local | fe7b09a0 | 2026-10-16 | 24 | none |  |
| `claude/nice-tesla-dit5zp` | origin | f8c8b80e | 2026-10-16 | 230 | none |  |
| `claude/modest-johnson-9p9ep0` | origin | 62cd40ad | 2026-10-16 | 135 | none |  |
| `claude/logo-design-trademark-bb4d3d` | local | fe8a5f5a | 2026-10-16 | 25 | none |  |
| `claude/intelligent-villani-55795f` | origin local | 891db430 | 2026-10-16 | 544 | none |  |
| `claude/homepage-logo-change-724da3` | local | 38651f21 | 2026-10-16 | 528 | none |  |
| `claude/hari-global-ui-booking-35c614` | local | c1742457 | 2026-10-16 | 546 | none |  |
| `claude/form-issue-customer-support-0b0af8` | origin local | a5edce9a | 2026-10-16 | 135 | none |  |
| `claude/ci-green-tm2` | origin local | a75267b8 | 2026-10-16 | 543 | none |  |
| `check-pr25-head-ecaa243` | vps | ecaa2431 | 2026-10-16 | 540 | none |  |
| `candidate-pr25-on-tm4` | vps local | c3aeeba8 | 2026-10-16 | 542 | none |  |
| `booking-fix-20261016` | vps | c0591b99 | 2026-10-16 | 545 | none |  |
| `wa-form-20261015` | local | 71862901 | 2026-10-15 | 518 | none |  |
| `ticket-logo-20261015` | vps local | 21482ace | 2026-10-15 | 513 | none |  |
| `ticket-letterhead-20261015` | vps | d06476c3 | 2026-10-15 | 511 | none |  |
| `smartbook-p2-20261015` | vps local | 75d50723 | 2026-10-15 | 510 | none |  |
| `shari-smart-ai-20261015` | local | bea0420a | 2026-10-15 | 524 | none |  |
| `release-20261015-p9` | vps | 21482ace | 2026-10-15 | 513 | none |  |
| `release-20261015-p8` | vps | ce43f847 | 2026-10-15 | 512 | none |  |
| `release-20261015-p7` | vps | d06476c3 | 2026-10-15 | 511 | none |  |
| `release-20261015-p6` | vps | 75d50723 | 2026-10-15 | 510 | none |  |
| `release-20261015-p5` | vps | 5f644b44 | 2026-10-15 | 509 | none |  |
| `release-20261015-p4` | vps | a7ee48a9 | 2026-10-15 | 506 | none |  |
| `release-20261015-p3` | vps | 8a0f58eb | 2026-10-15 | 505 | none |  |
| `release-20261015-p2` | vps | 086064bc | 2026-10-15 | 504 | none |  |
| `release-20261015-p11` | vps | 94ea7dd1 | 2026-10-15 | 515 | none |  |
| `release-20261015-p10` | vps | 5db37de8 | 2026-10-15 | 514 | none |  |
| `quick-form-20261015` | local | 73d9d668 | 2026-10-15 | 521 | none |  |
| `opus-upgrade-20261015` | vps local | local:235f1bcf, vps:94ea7dd1 | 2026-10-15 | 517 | none |  |
| `leftovers-20261015` | local | 07a4e166 | 2026-10-15 | 519 | none |  |
| `claude/whatsapp-booking-automation-2ed922` | local | ce7ebcaf | 2026-10-15 | 516 | none |  |
| `claude/shreehariglobal-booking-upgrade-d5ad19` | local | ce43f847 | 2026-10-15 | 512 | none |  |
| `claude/logo-trademark-upload-178fc9` | local | ce43f847 | 2026-10-15 | 512 | none |  |
| `claude/beautiful-curie-d50495` | local | d06476c3 | 2026-10-15 | 511 | none | yes |
| `claude/ai-ticket-booking-system-ee32a9` | local | 07a4e166 | 2026-10-15 | 519 | none |  |
| `claude/admin-page-company-details-fbcc65` | origin local | 09fb920d | 2026-10-15 | 23 | none | yes |
| `claude/admin-customer-list-optimize-181327` | local | bea0420a | 2026-10-15 | 524 | none |  |
| `ai-booking-20261015` | local | d41c67d6 | 2026-10-15 | 520 | none |  |
| `agent-desk-20261015` | vps | ce43f847 | 2026-10-15 | 512 | none |  |
| `vp-20261014` | vps local | 77af7259 | 2026-10-14 | 503 | none |  |
| `vis-trust` | local | f8d12be3 | 2026-10-14 | 482 | none |  |
| `vis-themes` | local | 3fb14220 | 2026-10-14 | 483 | none |  |
| `vis-perf` | local | c6072bbd | 2026-10-14 | 482 | none |  |
| `vis-nav` | local | 25d9be1f | 2026-10-14 | 482 | none |  |
| `vis-hd` | local | 3939f114 | 2026-10-14 | 482 | none |  |
| `vis-biz` | local | e004cdd8 | 2026-10-14 | 483 | none |  |
| `release-20261014-vp1` | vps | 77af7259 | 2026-10-14 | 503 | none |  |
| `claude/smartbook-final-prompt-v5-5069f9` | local | 77af7259 | 2026-10-14 | 503 | none |  |
| `claude/shreehari-global-app-ec9933` | local | 77af7259 | 2026-10-14 | 503 | none |  |
| `ccr-3a34453e-guiug2` | origin | c0af18a3 | 2026-10-13 | 144 | none |  |
| `warout-20261010` | vps | b71bf505 | 2026-10-10 | 479 | none |  |
| `release-20261010-wr1` | vps | b71bf505 | 2026-10-10 | 479 | none |  |
| `codex/whatsapp-saver-20261010` | origin | fa966fef | 2026-10-10 | 265 | none |  |
| `claude/whatsapp-agent-routing-bot-95a07c` | local | b71bf505 | 2026-10-10 | 479 | none |  |
| `release-20261009-wa3` | vps | 6862f74f | 2026-10-09 | 473 | none |  |
| `release-20261009-wa2` | vps | f63a0d50 | 2026-10-09 | 472 | none |  |
| `release-20261009-wa1` | vps | f98a2d50 | 2026-10-09 | 464 | none |  |
| `release-20261009-sc1` | vps | 8923e273 | 2026-10-09 | 471 | none |  |
| `release-20261009-gd1` | vps | 99b44ef8 | 2026-10-09 | 477 | none |  |
| `claude/bus-booking-app-design-0b0be2` | local | 99b44ef8 | 2026-10-09 | 477 | none |  |
| `aiwa-20261009` | vps local | 6862f74f | 2026-10-09 | 473 | none |  |
| `smart-20261008` | vps local | 4ad0caf1 | 2026-10-08 | 416 | none |  |
| `release-20261008-sm4` | vps | 4ad0caf1 | 2026-10-08 | 416 | none |  |
| `release-20261008-sm3` | vps | a809461b | 2026-10-08 | 415 | none |  |
| `release-20261008-sm2` | vps | cb936ce7 | 2026-10-08 | 414 | none |  |
| `release-20261008-sm1` | vps | 500797c3 | 2026-10-08 | 413 | none |  |
| `release-20261008-pr1` | vps | 1ed28b3f | 2026-10-08 | 463 | none |  |
| `release-20261008-pm1` | vps | fc77e130 | 2026-10-08 | 417 | none |  |
| `release-20261008-ex1` | vps | cfbdcbbe | 2026-10-08 | 411 | none |  |
| `release-20261008-ai4` | vps | 4b29b0e0 | 2026-10-08 | 410 | none |  |
| `release-20261008-ai3` | vps | 1fdb18ca | 2026-10-08 | 409 | none |  |
| `release-20261008-ai2` | vps | 71a3f41c | 2026-10-08 | 408 | none |  |
| `release-20261008-ai1` | vps | 110496c2 | 2026-10-08 | 407 | none |  |
| `prem-tkt` | local | 213591c5 | 2026-10-08 | 423 | none |  |
| `prem-sec` | local | e8640157 | 2026-10-08 | 422 | none |  |
| `prem-fc` | local | fc77e130 | 2026-10-08 | 417 | none |  |
| `prem-fb` | local | 96883e2e | 2026-10-08 | 422 | none |  |
| `prem-fa` | local | dd9c4716 | 2026-10-08 | 420 | none |  |
| `prem-adm` | local | bb2073c2 | 2026-10-08 | 421 | none |  |
| `prem-20261008-pr1` | vps | 1ed28b3f | 2026-10-08 | 463 | none |  |
| `prem-20261008` | vps | fc77e130 | 2026-10-08 | 417 | none |  |
| `fix-20261008` | vps | 4b29b0e0 | 2026-10-08 | 410 | none |  |
| `extra-20261008` | vps local | cfbdcbbe | 2026-10-08 | 411 | none |  |
| `claude/shreehariglobal-ai-upgrade-57f7a3` | local | 1ed28b3f | 2026-10-08 | 463 | none |  |
| `claude/hari-global-app-upgrade-20d7d3` | local | 1ed28b3f | 2026-10-08 | 463 | none |  |
| `claude/application-analysis-b9beba` | local | 289962d2 | 2026-10-08 | 23 | none |  |
| `claude/ai-booking-platform-upgrade-ce93df` | local | cfbdcbbe | 2026-10-08 | 411 | none |  |
| `release-20261007-pk1` | vps | d6b32aba | 2026-10-07 | 401 | none |  |
| `release-20261007-lg2` | vps | b675a95b | 2026-10-07 | 406 | none |  |
| `release-20261007-lg1` | vps | feee0449 | 2026-10-07 | 405 | none |  |
| `release-20261007-fx2` | vps | e0f3b3f6 | 2026-10-07 | 403 | none |  |
| `release-20261007-fx1` | vps | 14415ca1 | 2026-10-07 | 402 | none |  |
| `login-20261007` | vps local | b675a95b | 2026-10-07 | 406 | none |  |
| `fix-20261007b` | vps local | e0f3b3f6 | 2026-10-07 | 403 | none |  |
| `fix-20261007` | vps local | 14415ca1 | 2026-10-07 | 402 | none |  |
| `claude/website-feature-issues-e1cd15` | local | e0f3b3f6 | 2026-10-07 | 403 | none |  |
| `claude/lao-login-otp-system-3c665d` | local | e0f3b3f6 | 2026-10-07 | 403 | none |  |
| `aimk-20261006` | vps local | d6b32aba | 2026-10-07 | 401 | none |  |
| `wam-20261006-w3` | vps | c4b60de0 | 2026-10-06 | 393 | none |  |
| `wam-20261006-w2` | vps | 51cb62d6 | 2026-10-06 | 392 | none |  |
| `wam-20261006-w1` | vps | b88fe903 | 2026-10-06 | 391 | none |  |
| `release-20261006-w3` | vps | c4b60de0 | 2026-10-06 | 393 | none |  |
| `release-20261006-w2` | vps | 51cb62d6 | 2026-10-06 | 392 | none |  |
| `release-20261006-w1` | vps | b88fe903 | 2026-10-06 | 391 | none |  |
| `release-20261006-off5` | vps | fff9d34a | 2026-10-06 | 400 | none |  |
| `release-20261006-off4` | vps | 8e18431e | 2026-10-06 | 399 | none |  |
| `release-20261006-off3` | vps | ddf93fbf | 2026-10-06 | 398 | none |  |
| `release-20261006-off2` | vps | 1eee682f | 2026-10-06 | 397 | none |  |
| `release-20261006-off1` | vps | f5261af3 | 2026-10-06 | 396 | none |  |
| `release-20261006-aim2` | vps | 46c78b49 | 2026-10-06 | 395 | none |  |
| `release-20261006-aim1` | vps | 37d62f48 | 2026-10-06 | 394 | none |  |
| `claude/whatsapp-manager-admin-panel-be396d` | local | c4b60de0 | 2026-10-06 | 393 | none |  |
| `claude/whatsapp-advanced-features-7c15fe` | local | c4b60de0 | 2026-10-06 | 393 | none |  |
| `upgrade-20261005` | vps | f5e6aa48 | 2026-10-05 | 359 | none |  |
| `release-20261005-w2` | vps | eb9e8292 | 2026-10-05 | 387 | none |  |
| `release-20261005-w1` | vps | 789f0de3 | 2026-10-05 | 386 | none |  |
| `release-20261005-n7` | vps | 0cc2be1b | 2026-10-05 | 371 | none |  |
| `release-20261005-n6` | vps | 57858d06 | 2026-10-05 | 370 | none |  |
| `release-20261005-n5` | vps | 58a03363 | 2026-10-05 | 367 | none |  |
| `release-20261005-n4` | vps | fbfbadd0 | 2026-10-05 | 365 | none |  |
| `release-20261005-n3` | vps | c257780d | 2026-10-05 | 364 | none |  |
| `release-20261005-n2` | vps | b306889e | 2026-10-05 | 363 | none |  |
| `release-20261005-n1` | vps | bf70a8bc | 2026-10-05 | 362 | none |  |
| `release-20261005-h8` | vps | 207db053 | 2026-10-05 | 358 | none |  |
| `release-20261005-h7` | vps | c7ed638b | 2026-10-05 | 357 | none |  |
| `release-20261005-h6` | vps | 548b1e6f | 2026-10-05 | 356 | none |  |
| `release-20261005-h5` | vps | f704e3f7 | 2026-10-05 | 355 | none |  |
| `release-20261005-h4` | vps | f1162cc2 | 2026-10-05 | 354 | none |  |
| `release-20261005-h3` | vps | 35660568 | 2026-10-05 | 353 | none |  |
| `release-20261005-h2` | vps | 23b4c875 | 2026-10-05 | 352 | none |  |
| `release-20261005-h1` | vps | 28f91ff1 | 2026-10-05 | 351 | none |  |
| `release-20261005-f2` | vps | 0abc5161 | 2026-10-05 | 383 | none |  |
| `release-20261005-f1` | vps | d862c062 | 2026-10-05 | 382 | none |  |
| `release-20261005-b8` | vps | 65109ee3 | 2026-10-05 | 384 | none |  |
| `release-20261005-b6` | vps | 14100687 | 2026-10-05 | 381 | none |  |
| `release-20261005-b5` | vps | e2f65dcf | 2026-10-05 | 380 | none |  |
| `release-20261005-b4` | vps | e275167c | 2026-10-05 | 379 | none |  |
| `release-20261005-b3` | vps | d734004c | 2026-10-05 | 378 | none |  |
| `release-20261005-b2` | vps | 7ecef4c6 | 2026-10-05 | 377 | none |  |
| `release-20261005-b1` | vps | cfae2a9d | 2026-10-05 | 376 | none |  |
| `release-20261005-ai2` | vps | 5c59d4c9 | 2026-10-05 | 389 | none |  |
| `release-20261005-ai1` | vps | ad8824fd | 2026-10-05 | 385 | none |  |
| `release-20261005-ad1` | vps | 35b9e22f | 2026-10-05 | 369 | none |  |
| `order-20261005-w2` | vps | eb9e8292 | 2026-10-05 | 387 | none |  |
| `order-20261005-w1` | vps | 789f0de3 | 2026-10-05 | 386 | none |  |
| `naya-20261005-b8` | vps | 65109ee3 | 2026-10-05 | 384 | none |  |
| `naya-20261005-b7` | vps | a9fda453 | 2026-10-05 | 382 | none |  |
| `naya-20261005-b6` | vps | 14100687 | 2026-10-05 | 381 | none |  |
| `naya-20261005-b5` | vps | e2f65dcf | 2026-10-05 | 380 | none |  |
| `naya-20261005-b4` | vps | e275167c | 2026-10-05 | 379 | none |  |
| `naya-20261005-b3` | vps | d734004c | 2026-10-05 | 378 | none |  |
| `naya-20261005-b2` | vps | 7ecef4c6 | 2026-10-05 | 377 | none |  |
| `nav-full-20261005` | vps | 302067bc | 2026-10-05 | 375 | none |  |
| `fin-20261005-f2` | vps | 0abc5161 | 2026-10-05 | 383 | none |  |
| `fin-20261005-f1` | vps | d862c062 | 2026-10-05 | 382 | none |  |
| `claude/ticket-delivery-system-d2cf91` | local | eb9e8292 | 2026-10-05 | 387 | none |  |
| `claude/shg-india-nepal-map-5eb6ba` | local | 302067bc | 2026-10-05 | 375 | none |  |
| `claude/shg-admin-agent-financial-0444f4` | local | 0abc5161 | 2026-10-05 | 383 | none |  |
| `claude/sad-hodgkin-9a905a` | local | 5bf5e28b | 2026-10-05 | 368 | none |  |
| `claude/nervous-feynman-2d1aeb` | local | 5bf5e28b | 2026-10-05 | 368 | none |  |
| `claude/naya-update-bug-fix-50ace7` | local | 65109ee3 | 2026-10-05 | 384 | none |  |
| `claude/advanced-navigation-customer-mgmt-876894` | local | f5e6aa48 | 2026-10-05 | 359 | none |  |
| `claude/adsense-ticket-problems-ac4b5c` | local | 5bf5e28b | 2026-10-05 | 368 | none |  |
| `aisdriver-20261005` | vps | 5c59d4c9 | 2026-10-05 | 389 | none |  |
| `aisdefault-20261005` | vps | ad8824fd | 2026-10-05 | 385 | none |  |
| `ads-20261005` | vps local | 35b9e22f | 2026-10-05 | 369 | none |  |
| `release-20261004-w1` | vps | 0ee6bdcd | 2026-10-04 | 333 | none |  |
| `release-20261004-r2` | vps | d75c8245 | 2026-10-04 | 311 | none |  |
| `release-20261004-r1` | vps | ee8e8cd8 | 2026-10-04 | 308 | none |  |
| `release-20261004-p4` | vps | f3a4280d | 2026-10-04 | 347 | none |  |
| `release-20261004-p3` | vps | 778dfc5e | 2026-10-04 | 345 | none |  |
| `release-20261004-p2` | vps | ca494b8c | 2026-10-04 | 336 | none |  |
| `release-20261004-p1` | vps | a6153802 | 2026-10-04 | 335 | none |  |
| `release-20261004-m7` | vps | aa21797f | 2026-10-04 | 306 | none |  |
| `release-20261004-m6` | vps | 8cba72a0 | 2026-10-04 | 305 | none |  |
| `release-20261004-m5` | vps | dcb0ddc1 | 2026-10-04 | 304 | none |  |
| `release-20261004-m4` | vps | d6b59083 | 2026-10-04 | 303 | none |  |
| `release-20261004-m3` | vps | 9bed4250 | 2026-10-04 | 302 | none |  |
| `release-20261004-m2` | vps | 1a18c837 | 2026-10-04 | 301 | none |  |
| `release-20261004-m1` | vps | a6db2383 | 2026-10-04 | 300 | none |  |
| `release-20261004-d7` | vps | fca268d4 | 2026-10-04 | 327 | none |  |
| `release-20261004-d6` | vps | 1c3c6735 | 2026-10-04 | 325 | none |  |
| `release-20261004-d5` | vps | 41bc0c5f | 2026-10-04 | 323 | none |  |
| `release-20261004-d4` | vps | e3236543 | 2026-10-04 | 321 | none |  |
| `release-20261004-d3` | vps | 750d44c7 | 2026-10-04 | 320 | none |  |
| `release-20261004-d2` | vps | cd732b80 | 2026-10-04 | 319 | none |  |
| `release-20261004-d1` | vps | 0d809261 | 2026-10-04 | 318 | none |  |
| `redesign-20261004-staging` | vps | ee8e8cd8 | 2026-10-04 | 308 | none |  |
| `live-20261004-p4m7` | vps | 53019d9d | 2026-10-04 | 349 | none |  |
| `live-20261004-p2m6` | vps local | 225122e2 | 2026-10-04 | 344 | none |  |
| `live-20261004-p2m5` | vps local | b2047992 | 2026-10-04 | 342 | none |  |
| `live-20261004-m4d7` | vps local | e13bb23e | 2026-10-04 | 328 | none |  |
| `live-20261004-m3` | vps local | 2fb7757d | 2026-10-04 | 314 | none |  |
| `desks-20261004` | vps | 4e372c20 | 2026-10-04 | 334 | none |  |
| `codex/amoled-depth-blueprint-20261004` | origin | 1fc4c15a | 2026-10-04 | 255 | none |  |
| `claude/shreehari-website-redesign-42dd72` | local | f3a4280d | 2026-10-04 | 347 | none |  |
| `claude/hari-global-redesign-58984c` | local | d75c8245 | 2026-10-04 | 311 | none |  |
| `claude/hari-global-bus-booking-a7f4cd` | local | 4e372c20 | 2026-10-04 | 334 | none |  |
| `claude/aisensy-whatsapp-integration-4c7244` | local | aa21797f | 2026-10-04 | 306 | none |  |
| `anim-20261004` | vps | d75c8245 | 2026-10-04 | 311 | none |  |
| `amoled-20261004` | vps | f3a4280d | 2026-10-04 | 347 | none |  |
| `release-20261003-n1` | vps | f30b2d1e | 2026-10-03 | 294 | none |  |
| `release-20261003-c3` | vps | b1bd4fc0 | 2026-10-03 | 293 | none |  |
| `release-20261003-c2` | vps | 0a49bef8 | 2026-10-03 | 292 | none |  |
| `release-20261003-c1` | vps | 57feb6af | 2026-10-03 | 291 | none |  |
| `release-20261003-a5` | vps | 3ba518bd | 2026-10-03 | 299 | none |  |
| `release-20261003-a4` | vps | f35b3c10 | 2026-10-03 | 298 | none |  |
| `release-20261003-a3` | vps | c2be6ee4 | 2026-10-03 | 297 | none |  |
| `release-20261003-a2` | vps | d7880e05 | 2026-10-03 | 296 | none |  |
| `release-20261003-a1` | vps | 7aac663b | 2026-10-03 | 295 | none |  |
| `github-sync-20261003` | vps | f30b2d1e | 2026-10-03 | 294 | none |  |
| `claude/xenodochial-varahamihira-dafe39` | local | b1bd4fc0 | 2026-10-03 | 293 | none |  |
| `claude/website-analysis-improvements-84f853` | local | d32f065f | 2026-10-03 | 23 | none |  |
| `claude/agent-commission-panel-5d363a` | local | f30b2d1e | 2026-10-03 | 294 | none |  |
| `release-20261002-s9` | vps | 3d8b0d94 | 2026-10-02 | 282 | none |  |
| `release-20261002-s8` | vps | de5741ce | 2026-10-02 | 281 | none |  |
| `release-20261002-s7` | vps | 54dfbb93 | 2026-10-02 | 280 | none |  |
| `release-20261002-s6` | vps | f472d5b1 | 2026-10-02 | 279 | none |  |
| `release-20261002-s5` | vps | 7fcc8403 | 2026-10-02 | 278 | none |  |
| `release-20261002-s4` | vps | bd7bf46f | 2026-10-02 | 277 | none |  |
| `release-20261002-s3` | vps | 0156221d | 2026-10-02 | 276 | none |  |
| `release-20261002-s2` | vps | 902c91f3 | 2026-10-02 | 275 | none |  |
| `release-20261002-s11` | vps | afaf8159 | 2026-10-02 | 288 | none |  |
| `release-20261002-s10` | vps | 5a658368 | 2026-10-02 | 285 | none |  |
| `release-20261002` | vps | 35416c8a | 2026-10-02 | 270 | none |  |
| `github-sync-20261002` | vps local | 41699f1b | 2026-10-02 | 290 | none |  |
| `claude/website-audit-improvements-826c2a` | local | 6a1b8e97 | 2026-10-02 | 198 | none |  |
| `claude/shreehari-global-upgrade-746a70` | local | 35416c8a | 2026-10-02 | 270 | none |  |
| `claude/shg-continuation-oct-2-1edf2b` | local | afaf8159 | 2026-10-02 | 288 | none |  |
| `claude/eloquent-shirley-4186d4` | local | 902c91f3 | 2026-10-02 | 275 | none |  |
| `claude/automatic-discount-fix-bf507e` | local | 0c8c2f8b | 2026-10-02 | 279 | none |  |
| `claude/agent-panel-realtime-sync-90edf1` | local | 5a658368 | 2026-10-02 | 285 | none |  |
| `github-live-20261001` | vps | 5e63651a | 2026-10-01 | 261 | none |  |
| `codex/fleet-chalani-selector-20261001` | origin | 1394d430 | 2026-10-01 | 260 | none |  |
| `codex/continuation-fixes-20261001` | origin | af0be233 | 2026-10-01 | 258 | none |  |

</details>

<details><summary>2026-09: 60 branches</summary>

| branch | where | tip | last commit | ahead of live | merge-base | wt |
|---|---|---|---|---|---|---|
| `main` | origin | b9e8c75e | 2026-09-30 | 226 | none |  |
| `claude/youthful-brahmagupta-do2nhl` | origin | c994838e | 2026-09-30 | 244 | none |  |
| `claude/project-thread-rg55gt` | origin | 489af7d6 | 2026-09-30 | 254 | none |  |
| `claude/modest-allen-htkca0` | origin | 5976419e | 2026-09-30 | 226 | none |  |
| `claude/practical-newton-o5sw6h` | origin | 13075bd9 | 2026-09-29 | 234 | none |  |
| `claude/quirky-ramanujan-emtd6f` | origin | 9aab6b83 | 2026-09-28 | 147 | none |  |
| `release/release-20260927` | origin | 63058384 | 2026-09-27 | 342 | none |  |
| `release/finish-20260927` | origin | c08ec5a8 | 2026-09-27 | 346 | none |  |
| `release/agreements-20260927` | origin | 691fb01c | 2026-09-27 | 343 | none |  |
| `release/merge-live-20260926` | origin | 85ddde63 | 2026-09-26 | 321 | none |  |
| `claude/project-thread-a55oyq` | origin | 554adf60 | 2026-09-26 | 294 | none |  |
| `claude/zen-mendel-d37e1f` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/zen-goldstine-940d38` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/wonderful-almeida-8cb2b2` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/shreehariglobal-form-design-275542` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/shreehari-management-upgrade-9e3c38` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/shreehari-management-upgrade-3fc79f` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/shreehari-global-upgrade-myl45u` | origin | e0515e46 | 2026-09-25 | 155 | none |  |
| `claude/shreehari-digital-form-9d9dd9` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/serene-franklin-27036d` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/s-hari-meta-api-token-3f274d` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/s-hari-global-video-ad-e97e89` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/relaxed-rubin-69qq7k` | origin | 961efac5 | 2026-09-25 | 143 | none |  |
| `claude/project-thread-ifyqrp` | origin | 5293702e | 2026-09-25 | 136 | none |  |
| `claude/peaceful-tereshkova-fecc05` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/peaceful-hypatia-d802b4` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/new-session-670543` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/nervous-pascal-1197aa` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/laughing-ellis-640d06` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/intelligent-swirles-9f5537` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/integration-2026-09-25` | origin | a6a62bf5 | 2026-09-25 | 223 | none |  |
| `claude/hostinger-plugin-install-ecf2f9` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/hostinger-plugin-install-4466de` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/hari-global-admin-upgrade-1f4815` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/hari-global-ad-video-670ae1` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/awesome-babbage-d5448c` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/agitated-benz-f8c2de` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/agent-verification-system-d8edf0` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/affectionate-turing-850bce` | local | 08f48fcf | 2026-09-25 | 134 | none |  |
| `claude/shg-app-ui-ux-upgrade-5parie` | origin | 9f3e9b77 | 2026-09-24 | 141 | none |  |
| `claude/mero-ai-ticket-system-keatp1` | origin | 80b006d3 | 2026-09-24 | 142 | none |  |
| `claude/hari-global-whatsapp-ops-c8iiof` | origin | 358e3ae4 | 2026-09-24 | 184 | none |  |
| `claude/ai-website-analytics-upgrade-6slchb` | origin | fbfb2d79 | 2026-09-24 | 134 | none |  |
| `claude/shree-hari-system-upgrade-1ce886` | local | e500b867 | 2026-09-16 | 204 | none |  |
| `claude/shreehari-pwa-upgrade-781242` | local | 707f57d9 | 2026-09-13 | 196 | none |  |
| `claude/ticket-rendering-download-2d6fda` | local | bbb40cd7 | 2026-09-12 | 191 | none |  |
| `claude/shree-hari-perf-audit-9f5ba4` | local | 06aadf3c | 2026-09-12 | 194 | none |  |
| `claude/seat-numbering-format-1e3bac` | local | b8810599 | 2026-09-11 | 190 | none |  |
| `claude/png-agent-chalani` | local | 45b9454b | 2026-09-11 | 189 | none |  |
| `claude/excel-agent-code-update-a74137` | local | 45b9454b | 2026-09-11 | 189 | none |  |
| `claude/frosty-wilbur-603508` | local | cdc012e2 | 2026-09-10 | 185 | none |  |
| `claude/unified-booking-system-8f1b14` | local | 83522f90 | 2026-09-08 | 181 | none |  |
| `claude/twilio-sms-whatsapp-fix-aef155` | local | d6956a0a | 2026-09-08 | 179 | none |  |
| `claude/shariglobal-ticket-booking-optimize-765b36` | local | 411b8083 | 2026-09-08 | 183 | none |  |
| `claude/master-prompt-execute-e1d5b9` | local | 411b8083 | 2026-09-08 | 183 | none |  |
| `claude/quickbot-passive-brain-05f682` | local | cec7dc19 | 2026-09-07 | 165 | none |  |
| `claude/ai-ticketing-multi-user-600cd6` | local | 4beb2042 | 2026-09-07 | 160 | none |  |
| `claude/shreehariglobal-audit-98b1cf` | local | 1797f4a0 | 2026-09-06 | 152 | none |  |
| `claude/quick-ticket-automation-34879b` | local | 5a058d61 | 2026-09-06 | 153 | none |  |
| `claude/optimistic-kowalevski-6bdb39` | local | 84dfc87c | 2026-09-05 | 130 | none |  |

</details>

<details><summary>2026-08: 22 branches</summary>

| branch | where | tip | last commit | ahead of live | merge-base | wt |
|---|---|---|---|---|---|---|
| `worktree-agent-ac2b3804db9cc2c05` | local | c2db8a35 | 2026-08-29 | 55 | none |  |
| `worktree-agent-ab913fe994b74aa15` | local | c2db8a35 | 2026-08-29 | 55 | none |  |
| `claude/angry-rhodes-0446a4` | local | 50ce60d3 | 2026-08-27 | 33 | none |  |
| `erp-upgrade-2026-08` | local | fdf8f20c | 2026-08-11 | 24 | none |  |
| `master` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/whatsapp-ticket-automation-twilio-f30fa8` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/whatsapp-boat-ticket-system-79f558` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/shreehariuglobal-app-restore-6b4daf` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/shreehari-website-bug-fix-c35b21` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/shreehari-global-deploy-5d0c22` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/shari-global-smart-booking-e26fa4` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/quizzical-euler-620421` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/quirky-poincare-4d90ec` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/png-ticket-agent-code-6649b3` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/payment-token-integration-2c384c` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/kin-yesto-ai-sensy-deaflut-b20bd2` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/icici-pg-uat-deploy-937eb9` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/hello-9dcc14` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/hari-global-app-upgrade-62433d` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/gifted-williams-4fa168` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/extra-seat-management-dcddab` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |
| `claude/continuation-2026-10-01-87d605` | local | c8ff3f07 | 2026-08-04 | 22 | none |  |

</details>

## RELEASE-history (256)

| month | branches | on origin | on vps | local | with worktree |
|---|---|---|---|---|---|
| 2026-12 | 98 | 97 | 98 | 0 | 0 |
| 2026-11 | 135 | 135 | 135 | 3 | 0 |
| 2026-10 | 23 | 23 | 23 | 0 | 0 |

<details><summary>2026-12: 98 branches</summary>

`release-20261212-hi2`, `release-20261212-hi2b`, `release-20261210-fx10`, `release-20261210-fx10b`, `release-20261206-acct2`, `release-20261206-tc1`, `release-20261206-tc1b`, `release-20261204-vc6`, `release-20261205-hi1`, `release-20261205-idf1`, `release-20261205-idf1b`, `release-20261205-mg3`, `release-20261205-ob1`, `release-20261205-ob1b`, `release-20261205-ob1c`, `release-20261205-sig1`, `release-20261205-sig1b`, `release-20261205-sp3`, `release-20261205-tk1`, `release-20261205-voice1`, `release-20261204-agd1`, `release-20261204-hb1`, `release-20261204-kyc1`, `release-20261204-kyc1b`, `release-20261204-mg2`, `release-20261204-ot1`, `release-20261204-ot1b`, `release-20261204-ot1c`, `release-20261204-ux2`, `release-20261204-vc1`, `release-20261204-vc2`, `release-20261204-vc3`, `release-20261204-vc4`, `release-20261204-vc5`, `release-20261203-ap26`, `release-20261203-av1`, `release-20261203-cs1`, `release-20261203-g4`, `release-20261203-g4b`, `release-20261203-g4c`, `release-20261203-mc1`, `release-20261203-mc2`, `release-20261203-mc3`, `release-20261203-pn1`, `release-20261203-rm1`, `release-20261203-sj0`, `release-20261203-sj0c`, `release-20261203-sj1`, `release-20261203-sj2`, `release-20261203-vt1`, `release-20261202-aiscamp1`, `release-20261202-bk1`, `release-20261202-cc2`, `release-20261202-cc2b`, `release-20261202-dup1`, `release-20261202-map3b`, `release-20261202-vs1`, `release-20261202-vs1b`, `release-20261202-wasave1`, `release-20261201-acct1`, `release-20261201-app1`, `release-20261201-app2`, `release-20261201-cc1`, `release-20261201-cc1b`, `release-20261201-cc1c`, `release-20261201-fp1`, `release-20261201-map0`, `release-20261201-map1`, `release-20261201-map2`, `release-20261201-npsave1`, `release-20261201-npsave2`, `release-20261201-ops1`, `release-20261201-ops2`, `release-20261201-ops3`, `release-20261201-ops4`, `release-20261201-otp1`, `release-20261201-otp1b`, `release-20261201-otp2`, `release-20261201-otp3`, `release-20261201-otp4`, `release-20261201-otp5`, `release-20261201-otp6`, `release-20261201-pay1c`, `release-20261201-pj1`, `release-20261201-pj2`, `release-20261201-pj3`, `release-20261201-pj4`, `release-20261201-pj5`, `release-20261201-speed1`, `release-20261201-speed2`, `release-20261201-speed2b`, `release-20261201-waai1`, `release-20261201-wad1`, `release-20261201-wad1b`, `release-20261202-map3a`, `release-20261202-wc1`, `release-20261202-wc1b`, `release-20261201-aid1`

</details>

<details><summary>2026-11: 135 branches</summary>

`release-20261130-au5`, `release-20261130-bank1`, `release-20261130-bank2`, `release-20261130-crew1`, `release-20261130-fx7`, `release-20261130-journey1`, `release-20261130-pay1`, `release-20261130-pay1b`, `release-20261130-pg1`, `release-20261130-pg2`, `release-20261130-pg3w0`, `release-20261130-qa1`, `release-20261130-scan1`, `release-20261129-au1`, `release-20261129-au2`, `release-20261129-au3`, `release-20261129-fx5`, `release-20261130-au4`, `release-20261130-fx6`, `release-20261126-fx1`, `release-20261126-fx2`, `release-20261126-fx3`, `release-20261126-fx4`, `release-20261126-mp4`, `release-20261125-cp1`, `release-20261125-el1`, `release-20261125-el2`, `release-20261125-mp1`, `release-20261125-mp1wx2`, `release-20261125-mp2`, `release-20261125-op5`, `release-20261125-wx1`, `release-20261125-wx2`, `release-20261125-wx3`, `release-20261125-wx4`, `release-20261125-wx5`, `release-20261125-wx6`, `release-20261122-lm3`, `release-20261122-nc1`, `release-20261121-gd1`, `release-20261121-lm1`, `release-20261121-lm2`, `release-20261121-nj1`, `release-20261121-nj2`, `release-20261120-al1`, `release-20261120-ch1`, `release-20261120-dx1`, `release-20261120-dx2`, `release-20261120-nf1`, `release-20261120-px2`, `release-20261120-px3`, `release-20261120-ux1`, `release-20261120-ux2`, `release-20261120-np1`, `release-20261120-np10`, `release-20261120-np11`, `release-20261120-np12`, `release-20261120-np13`, `release-20261120-np14`, `release-20261120-np15`, `release-20261120-np16`, `release-20261120-np2`, `release-20261120-np3`, `release-20261120-np4`, `release-20261120-np5`, `release-20261120-np6`, `release-20261120-np7`, `release-20261120-np8`, `release-20261120-np9`, `release-20261120-px1`, `release-20261118-livefix2`, `release-20261118-livefix`, `release-20261118-mv7`, `release-20261117-mv6`, `release-20261116-mv5`, `release-20261116-mv1`, `release-20261116-mv2`, `release-20261116-mv3`, `release-20261116-mv4`, `release-20261115-cf1`, `release-20261115-dc1`, `release-20261115-ld1`, `release-20261115-ld2`, `release-20261115-ld3`, `release-20261115-ld4`, `release-20261115-ld5`, `release-20261115-ld6`, `release-20261115-ld7`, `release-20261115-ld8`, `release-20261115-sp1`, `release-20261115-sp2`, `release-20261114-op1`, `release-20261114-or1`, `release-20261114-sa1`, `release-20261114-sb1`, `release-20261113-mg12`, `release-20261113-mg13`, `release-20261113-mg14`, `release-20261113-mg15`, `release-20261113-mg16`, `release-20261113-mg17`, `release-20261113-mg18`, `release-20261113-mg19`, `release-20261113-mg20`, `release-20261113-wg1`, `release-20261112-mg1`, `release-20261112-mg10`, `release-20261112-mg11`, `release-20261112-mg2`, `release-20261112-mg3`, `release-20261112-mg4`, `release-20261112-mg5`, `release-20261112-mg6`, `release-20261112-mg7`, `release-20261112-mg8`, `release-20261112-mg9`, `release-20261109-ts1`, `release-20261109-ts2`, `release-20261107-fh1`, `release-20261107-fh2`, `release-20261107-fh3`, `release-20261106-bo1`, `release-20261106-lc1`, `release-20261106-lc2`, `release-20261106-lc3`, `release-20261106-lc4`, `release-20261101-at1`, `release-20261101-at2`, `release-20261101-at3`, `release-20261101-at4`, `release-20261101-at5`, `release-20261101-fb1`, `release-20261101-fb2`, `release-20261101-md1`, `release-20261101-rec1`

</details>

<details><summary>2026-10: 23 branches</summary>

`release-20261031-idc10`, `release-20261031-idc4`, `release-20261031-idc5`, `release-20261031-idc6`, `release-20261031-idc7`, `release-20261031-idc8`, `release-20261031-idc9`, `release-20261030-af1`, `release-20261030-af2`, `release-20261030-idc1`, `release-20261030-idc2`, `release-20261030-idc3`, `release-20261030-sc1`, `release-20261030-sc2`, `release-20261029-ai1`, `release-20261029-au1`, `release-20261029-au2`, `release-20261029-mg1`, `release-20261029-mg2`, `release-20261029-mg3`, `release-20261029-ov1`, `release-20261028-agent-recovery1`, `release-20261028-agent-recovery2`

</details>

## MERGED-into-live (190)

| month | branches | on origin | on vps | local | with worktree |
|---|---|---|---|---|---|
| 2026-12 | 95 | 5 | 69 | 82 | 52 |
| 2026-11 | 81 | 4 | 54 | 65 | 11 |
| 2026-10 | 14 | 2 | 10 | 9 | 0 |

<details><summary>2026-12: 95 branches</summary>

`hi2-20261212` (wt), `fx10-20261210` (wt), `acct2-20261206` (wt), `tc1-20261206` (wt), `hi1-20261205` (wt), `idf1-20261205` (wt), `mg3-20261205` (wt), `mg3-p1` (wt), `mg3-p2` (wt), `mg3-p3` (wt), `mg3-p4` (wt), `mg3-p5` (wt), `mg3-p6` (wt), `ob1-20261205` (wt), `sp3-20261205` (wt), `tk1-20261205` (wt), `vc6-20261204`, `voice1-20261205` (wt), `livebase-20261205-mg3`, `acct2-20261204` (wt), `chal2-20261204` (wt), `disc2-20261204` (wt), `hisab-bot-20261204` (wt), `home2-20261204` (wt), `mg2-20261204`, `ot1-20261204` (wt), `ux2-20261204`, `vc1-20261204`, `worktree-agent-a5a4dd137cf6e265a`, `worktree-agent-abfc0eeaf889910d8`, `worktree-agent-ad9c0aae840385e65`, `worktree-agent-ae18028bdf25ae554`, `vc5m-20261204`, `agd1-20261204`, `hb1-20261204`, `kyc1-20261204`, `kyc1b-20261204`, `ot1c-20261204`, `vc5-20261204`, `a-p1-20261202`, `a-p2-20261203` (wt), `a-p2base-20261203`, `a-p3-20261203` (wt), `a-p4-20261203` (wt), `a-p5-20261203` (wt), `a-p6-20261203` (wt), `ap26-20261203`, `b-p1-20261202` (wt), `cs1-20261203` (wt), `map4-20261203` (wt), `mc1-20261203`, `mc2-20261203`, `mc3-20261203` (wt), `rm1-20261203`, `sj0-20261203` (wt), `sj0c-20261203` (wt), `sj2-20261203` (wt), `vt1-20261203`, `pn1-20261203`, `sj1-20261203`, `aid1-20261201`, `aiscamp1-20261202` (wt), `bk1-20261202` (wt), `cc2-20261202` (wt), `dup1-20261202` (wt), `map3-20261202` (wt), `map4-20261202` (wt), `wasave1-20261202`, `vs1-20261202`, `acct1-20261201` (wt), `app1-20261201` (wt), `cc1-20261201`, `cc1b-20261201`, `cc1c-20261201`, `fp1-20261201` (wt), `map0-20261130` (wt), `map2-20261201` (wt), `npsave1-20261201` (wt), `ops1-20261130` (wt), `ops1d-20261201`, `ops2d-20261201`, `ops3-20261201`, `pay1-20261130` (wt), `pj1-20261201`, `pj2-20261201`, `pj3-20261201`, `pj4-20261201`, `pj5-20261201` (wt), `speed1-20261201`, `speed2-20261201`, `waai1-20261201`, `wad1-20261201` (wt), `wc1-20261201` (wt), `live-sync-20261201-wc1`, `map0-20261201`

</details>

<details><summary>2026-11: 81 branches</summary>

`au5-20261130` (wt), `bank1-20261130` (wt), `bank2-20261130` (wt), `crew1-20261130`, `fx7-20261130` (wt), `journey1-20261130`, `pg1-20261130` (wt), `pg2-20261130` (wt), `pg3w0-20261130` (wt), `qa1-20261130` (wt), `scan1-20261130` (wt), `au1-base`, `au2-base`, `audit-20261129`, `fx5-20261129`, `live-sync-20261130`, `fx1-20261126`, `fx2-20261126`, `fx4-20261126` (wt), `mp4-20261125`, `cp1-20261125`, `fx1-fork-20261126`, `lg2-20261125`, `mp1-20261125`, `mp1-ch-20261125`, `mp1-dy-20261125`, `mp1-lg-20261125`, `mp1-pay-20261125`, `mp1-pre-wx1`, `mp1-tk-20261125`, `mp2-20261125`, `mp3-bot-20261125`, `op5-20261125`, `op5-credit-20261125`, `op5-exp-20261125`, `op5-hold-20261125`, `op5-pax-20261125`, `op5-swap-20261125`, `op5r-20261125`, `wx1-20261125`, `wx1-a-20261125`, `wx1-b-20261125`, `wx1-c1-20261125`, `wx1-c2-20261125`, `el1-20261125`, `el2-20261125`, `wx2-20261125`, `wx3-20261125`, `wx4-20261125`, `wx5-20261125`, `wx6-20261125`, `npj-20261121`, `applink-20261120`, `chips-20261120`, `d360b-20261120`, `px3b-20261120` (wt), `ux-motion-20261120`, `px2-20261120`, `px3-20261120`, `px1-20261119`, `masterv2-20261115`, `disc-20261115`, `lockdisc-20261115`, `login-code-first-20261115`, `spec3-20261115`, `spec4-20261115`, `assist-20261114`, `ops-20261114`, `super-ai-all-20261114`, `claude/mgmt-lock-hub-20261112`, `wa-greet-20261114`, `claude/seller-statement-20261109`, `claude/ticket-statement-20261109`, `claude/bus-fleet-management-system-d2c6f9`, `claude/bus-fleet-hub-20261107`, `claude/bus-ops-upgrade-20261105`, `claude/location-chalani-20261106`, `live-capture-20261106`, `claude/fb-secret-fallback`, `claude/live-capture-20261101`, `claude/release-wq1-on-capture`

</details>

<details><summary>2026-10: 14 branches</summary>

`claude/id-visiting-card-form-73c508`, `idc1-20261030`, `agentpro-20261030`, `agentpro2-20261030`, `live-agentpro-20261030`, `scan-staffa4-20261030`, `claude/management-upgrade-prompt-2fabe3`, `claude/s-hari-global-overhaul-0eaed2`, `claude/shreehari-global-upgrade-f030c2`, `audit-20261029`, `mgmt-20261029`, `agent-rec2-feats`, `fix/agent-erp-recovery-20261028`, `live-agent-rec2-20261028`

</details>

## Worktrees

| branch | path | class |
|---|---|---|
| `a-p2-20261203` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/a-p2` | MERGED-into-live |
| `a-p3-20261203` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/a-p3` | MERGED-into-live |
| `a-p4-20261203` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/a-p4` | MERGED-into-live |
| `a-p5-20261203` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/a-p5` | MERGED-into-live |
| `a-p6-20261203` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/a-p6` | MERGED-into-live |
| `acct1-20261201` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/acct1-20261201` | MERGED-into-live |
| `acct2-20261204` | `C:/S HARI PRJECT'/.claude/worktrees/agent-ae18028bdf25ae554` | MERGED-into-live |
| `acct2-20261206` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/acct2-20261206` | MERGED-into-live |
| `aiscamp1-20261202` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/aid1-20261201` | MERGED-into-live |
| `app1-20261201` | `C:/S HARI PRJECT'/.claude/worktrees/app1-20261201` | MERGED-into-live |
| `au5-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/audit-20261129` | MERGED-into-live |
| `b-p1-20261202` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/b-p1` | MERGED-into-live |
| `bank1-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/bank1-20261130` | MERGED-into-live |
| `bank2-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/bank2-20261130` | MERGED-into-live |
| `bk1-20261202` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/wizardly-bhabha-697975` | MERGED-into-live |
| `cb2-20261213` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/cb1-20261212` | UNMERGED-recent |
| `cc2-20261202` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/cc2-20261202` | MERGED-into-live |
| `chal2-20261204` | `C:/S HARI PRJECT'/.claude/worktrees/agent-ad9c0aae840385e65` | MERGED-into-live |
| `claude/admin-page-company-details-fbcc65` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/zealous-curie-4dc1f5` | OTHER-LINEAGE |
| `claude/beautiful-curie-d50495` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/determined-bell-63018a` | OTHER-LINEAGE |
| `claude/interactive-pdf-form-system-7bd71d` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/elegant-mayer-dd734d` | OTHER-LINEAGE |
| `cs1-20261203` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/a-p1` | MERGED-into-live |
| `disc2-20261204` | `C:/S HARI PRJECT'/.claude/worktrees/agent-a5a4dd137cf6e265a` | MERGED-into-live |
| `dup1-20261202` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/dup1-20261202` | MERGED-into-live |
| `fp1-20261201` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/fp1-20261201` | MERGED-into-live |
| `fx10-20261210` | `C:/S HARI PRJECT'/.claude/worktrees/fx10-20261210` | MERGED-into-live |
| `fx4-20261126` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/fx4-20261126` | MERGED-into-live |
| `fx7-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/fx5-20261129` | MERGED-into-live |
| `hi1-20261205` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/hi1-20261205` | MERGED-into-live |
| `hi2-20261212` | `C:/S HARI PRJECT'/.claude/worktrees/hi2-20261212` | MERGED-into-live |
| `hisab-bot-20261204` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/great-saha-3c8c90` | MERGED-into-live |
| `home2-20261204` | `C:/S HARI PRJECT'/.claude/worktrees/agent-abfc0eeaf889910d8` | MERGED-into-live |
| `idf1-20261205` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/idf1-20261205` | MERGED-into-live |
| `map0-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/map0-20261130` | MERGED-into-live |
| `map1-20261201` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/map1-20261201` | UNMERGED-recent |
| `map2-20261201` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/map2-20261201` | MERGED-into-live |
| `map3-20261202` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/map3-20261202` | MERGED-into-live |
| `map4-20261202` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/map4-20261202` | MERGED-into-live |
| `map4-20261203` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/map4-20261203` | MERGED-into-live |
| `mc3-20261203` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/mc1-20261203` | MERGED-into-live |
| `mg3-20261205` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/mg2-20261204` | MERGED-into-live |
| `mg3-p1` | `C:/S HARI PRJECT'/.claude/worktrees/wf_4358371b-9fd-1` | MERGED-into-live |
| `mg3-p2` | `C:/S HARI PRJECT'/.claude/worktrees/wf_4358371b-9fd-2` | MERGED-into-live |
| `mg3-p3` | `C:/S HARI PRJECT'/.claude/worktrees/wf_4358371b-9fd-3` | MERGED-into-live |
| `mg3-p4` | `C:/S HARI PRJECT'/.claude/worktrees/wf_4358371b-9fd-4` | MERGED-into-live |
| `mg3-p5` | `C:/S HARI PRJECT'/.claude/worktrees/wf_4358371b-9fd-5` | MERGED-into-live |
| `mg3-p6` | `C:/S HARI PRJECT'/.claude/worktrees/wf_4358371b-9fd-6` | MERGED-into-live |
| `npsave1-20261201` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/interesting-dewdney-e54a11` | MERGED-into-live |
| `ob1-20261205` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/ob1-20261205` | MERGED-into-live |
| `ops1-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/crew1-20261130` | MERGED-into-live |
| `ops4-20261201` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/ops1d-20261201` | UNMERGED-recent |
| `ot1-20261204` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/ot1-20261204` | MERGED-into-live |
| `otp1-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/youthful-nightingale-4b6750` | UNMERGED-recent |
| `pay1-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/pay1-20261130` | MERGED-into-live |
| `pg1-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/pg1-20261130` | MERGED-into-live |
| `pg2-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/pg2-20261130` | MERGED-into-live |
| `pg3w0-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/pg3w0-20261130` | MERGED-into-live |
| `phase0-20261213` | `C:/S HARI PRJECT'/.claude/worktrees/phase0-20261213` | LIVE |
| `pj5-20261201` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/nervous-hermann-17aa14` | MERGED-into-live |
| `production-booking-upgrade` | `C:/S HARI PRJECT'` | OTHER-LINEAGE |
| `px3b-20261120` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/master-v2` | MERGED-into-live |
| `qa1-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/qa1-20261130` | MERGED-into-live |
| `scan1-20261130` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/scan1-20261130` | MERGED-into-live |
| `sj0-20261203` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/sj0-20261203` | MERGED-into-live |
| `sj0c-20261203` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/sj0c-20261203` | MERGED-into-live |
| `sj2-20261203` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/sj1-20261203` | MERGED-into-live |
| `sp3-20261205` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/busy-curran-90b0ff` | MERGED-into-live |
| `tc1-20261206` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/tc1-20261206` | MERGED-into-live |
| `tk1-20261205` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/tk1-20261205` | MERGED-into-live |
| `vc2-20261204` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/vc1-20261204` | UNMERGED-recent |
| `voice1-20261205` | `C:/S HARI PRJECT'/.claude/worktrees/voice1-20261205b` | MERGED-into-live |
| `wad1-20261201` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/competent-elgamal-b395d6` | MERGED-into-live |
| `wc1-20261201` | `C:/S HARI PRJECT'/public_html/.claude/worktrees/nifty-pare-c42ed1` | MERGED-into-live |

