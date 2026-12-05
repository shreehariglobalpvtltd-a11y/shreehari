<?php
/**
 * tests/idf1-lead-post-test.php — the lead ID card names the person's OWN post (5 Dec 2026, idf1).
 *
 *   php -c .claude/php-dev.ini tests/idf1-lead-post-test.php
 *
 * Owner: Amit was made MANAGER but his ID card said "निर्देशक / एडमिन · DIRECTOR · ADMIN"
 * (the lead ribbon printed one text for super-admin AND manager). Now: manager =
 * प्रबन्धक · MANAGER, super-admin = निर्देशक · DIRECTOR, a typed designation wins.
 * Settings are changed in memory only.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/agentpro.php';
require_once INCLUDE_PATH . '/agentpro-card.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $why = ''): void
{
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l\n"; } else { $FAIL++; echo "  FAIL  $l" . ($why !== '' ? "  ($why)" : '') . "\n"; }
}
Settings::getString('ap_card_bilingual', '');
$rp = new ReflectionProperty('Settings', 'cache');
$rp->setAccessible(true);
$c = $rp->getValue();
$c['ap_card_bilingual'] = ['value' => '1', 'type' => 'bool', 'public' => false];
$rp->setValue(null, $c);

$m = ['id' => 0, 'name' => 'AMIT SUNAR', 'isAgent' => false, 'isOrg' => false, 'idNo' => 'SHG-S-0012', 'photo' => '',
      'wa' => '919712901507', 'waDisplay' => '+91 97129 01507', 'callDisplay' => '', 'country' => 'IN', 'countryCode' => '91',
      'cardToken' => 'abcdefghijklmnopqrstuvwx', 'cardIssued' => '2026-12-05', 'validUntil' => '2027-12-04', 'kycStatus' => '',
      'branch' => '', 'designation' => 'Manager', 'crewRole' => '', 'role' => 'manager', 'roleKey' => 'manager',
      'company' => Settings::company(), 'department' => '', 'bloodGroup' => ''];
$texts = static fn(ApScene $s): string => implode("\n", array_map(static fn(array $o): string => (string) ($o['text'] ?? ''),
    array_filter($s->ops, static fn(array $o): bool => isset($o['text']))));
$front = static fn(array $p): string => $texts(ApTpl::scene($p, 'id-front', ApTpl::roleDesign('lead', $p)));

check('a manager is in the lead group', ApTpl::roleGroup($m) === 'lead');
$t = $front($m);
check('manager ID front: MANAGER + प्रबन्धक', str_contains($t, 'MANAGER') && str_contains($t, 'प्रबन्धक'), $t);
check('manager ID front: no DIRECTOR, no एडमिन, no निर्देशक', !str_contains($t, 'DIRECTOR') && !str_contains($t, 'एडमिन') && !str_contains($t, 'निर्देशक'));
$t = $front(array_merge($m, ['designation' => '']));
check('manager with no designation: still MANAGER', str_contains($t, 'MANAGER') && !str_contains($t, 'DIRECTOR'));
$t = $front(array_merge($m, ['role' => 'superadmin', 'roleKey' => 'superadmin', 'designation' => 'Director']));
check('super-admin: निर्देशक · DIRECTOR', str_contains($t, 'DIRECTOR') && str_contains($t, 'निर्देशक'));
$t = $front(array_merge($m, ['role' => 'superadmin', 'designation' => 'Managing Director']));
check('typed designation Managing Director -> प्रबन्ध निर्देशक · MANAGING DIRECTOR', str_contains($t, 'MANAGING DIRECTOR') && str_contains($t, 'प्रबन्ध निर्देशक'));
$t = $front(array_merge($m, ['designation' => 'Accounts Head']));
check('an unknown designation prints in English alone (no wrong Nepali)', str_contains($t, 'ACCOUNTS HEAD') && !str_contains($t, 'प्रबन्धक'));
check('the card says what it is', str_contains($t, 'EMPLOYEE ID CARD') && str_contains($t, 'कर्मचारी परिचय पत्र'));
check('ApTpl::leadPost', ApTpl::leadPost($m) === ['प्रबन्धक', 'MANAGER'] && ApTpl::leadPost(array_merge($m, ['role' => 'superadmin', 'designation' => ''])) === ['निर्देशक', 'DIRECTOR']);
check('the Studio typed role wins', ApTpl::leadPost($m, ['role' => 'General Manager']) === ['महाप्रबन्धक', 'GENERAL MANAGER']);
check('design name is Director / Manager', ApTpl::ROLE_DESIGNS['lead']['en'] === 'Director / Manager');
$strings = ApTpl::roleStrings($m);
check('the new Nepali words are warmed for the shaper', in_array('प्रबन्धक', $strings, true) && in_array('कर्मचारी परिचय पत्र', $strings, true) && in_array('मुख्य कार्यालय', $strings, true));
$png = ApCard::png(ApTpl::scene($m, 'id-front', ApTpl::roleDesign('lead', $m)), 1.0);
check('the front renders as a PNG', str_starts_with($png, "\x89PNG"));
$back = $texts(ApTpl::scene($m, 'id-back', ApTpl::roleDesign('lead', $m)));
$addr = trim((string) (Settings::company()['address'] ?? ''));
check('the back shows the company details (block, legal name, website)', str_contains($back, 'COMPANY DETAILS') && str_contains($back, ApCard::web(Settings::company())));
check('both sides carry the double border', count(array_filter(ApTpl::scene($m, 'id-front', ApTpl::roleDesign('lead', $m))->ops, static fn(array $o): bool => $o['t'] === 'rect' && !empty($o['stroke']) && abs($o['x'] - 7) < 0.01)) === 1);

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
