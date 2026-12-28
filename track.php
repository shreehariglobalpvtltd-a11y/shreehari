<?php
/**
 * =====================================================================
 *  track.php?pnr=…&k=…  — "Where is my bus?" — मेरो बस कहाँ छ?
 *
 *  A public, keyed page for ONE booking: the trip's state, the coach's
 *  live position, minutes to the passenger's own boarding stop, and a
 *  button to share the same page with the family at home. Stand-alone
 *  (no app bundle, no map tiles, ~9 KB), so it opens in a second on any
 *  phone from the WhatsApp ticket link. 20 Oct 2026: a road map (the
 *  route's stored road line, the coach gliding along it) loads only when
 *  the passenger taps "Show map" - assets/js/track-map.js.
 *
 *  Honest by construction: a stale, inaccurate or off-route position is
 *  shown as "not live" with the reason — never a guessed dot. The same
 *  engine feeds the WhatsApp "bus is near" alert (includes/whereis.php).
 * ===================================================================== */

declare(strict_types=1);

define('SHG_APP', true);
require_once __DIR__ . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/whereis.php';
require_once INCLUDE_PATH . '/themetokens.php';   // the app's weekly accent (16 Nov 2026, P5-4a)
require_once INCLUDE_PATH . '/navlive.php';       // map2 (1 Dec 2026): this departure's push channel for the road map

Security::requireRateLimit('track_page', Security::clientIp(), 60, 60);

$pnr   = strtoupper(Security::clean((string) ($_GET['pnr'] ?? ''), 40));
$token = Security::clean((string) ($_GET['k'] ?? ''), 64);
$lang  = in_array($_GET['lang'] ?? '', ['en', 'hi', 'ne'], true) ? (string) $_GET['lang'] : '';

$booking = $pnr !== '' ? BookingService::findByPnr($pnr) : null;
$authed  = $booking !== null && WhereIs::authorised($booking, $token);
$status  = $authed ? WhereIs::status($booking) : null;
/* 30 Nov 2026 (Map Wave 0, #99): with the kill switch map_track_links_on off, a REAL key says
   "tracking is paused" (not "this link is broken"); a wrong key still gets the usual answer. */
$paused  = !$authed && $booking !== null && !WhereIs::linksOn() && WhereIs::keyMatches($booking, $token);

if ($lang === '') {
    // A +977 number reads Nepali first; everyone else Hindi first. English is one tap away.
    // 26 Nov 2026 (fx1), two fixes:
    //  - only for a valid key: a wrong key got Nepali for a real +977 ticket and Hindi for a PNR that
    //    does not exist, which told a stranger which PNRs are real;
    //  - the ticket's own country (bookings.contact_country_code, as Notify uses it) decides. The old test
    //    looked for "977" at the start of contact_phone, but that column holds the 10 digits WITHOUT the
    //    country code (normalisePhone drops it), so Nepal passengers were getting Hindi.
    $ccDigits = preg_replace('/\D/', '', (string) ($booking['contact_country_code'] ?? '')) ?? '';
    $phDigits = ltrim(preg_replace('/\D/', '', (string) ($booking['contact_phone'] ?? '')) ?? '', '0');
    $nepal    = $ccDigits === '977'
        || ($ccDigits === '' && (strlen($phDigits) === 13 && str_starts_with($phDigits, '977')
            || str_contains(strtolower((string) ($booking['id_type'] ?? '')), 'nepal')));
    $lang = $authed && $nepal ? 'ne' : 'hi';
    if ($paused && $nepal) {
        $lang = 'ne';   // a real key with tracking paused: the ticket's own language too
    }
}
/* 26 Nov 2026 (fx1): after this many seconds without a fresh answer from the server the page stops
   saying LIVE (the passenger's own phone lost its network, or the server is not answering) and shows
   the last position as "last seen ... - not live". 0 = off; never under 30 s (the page asks every 15 s). */
$staleSec = Settings::getInt('track_stale_sec', 60);
$staleSec = $staleSec > 0 ? max(30, min(600, $staleSec)) : 0;

$T = [
    'en' => ['title' => 'Where is my bus?', 'sub' => 'Live position for your ticket', 'notFound' => 'This link is not valid. Open the page from the message we sent you.',
             'paused' => 'Live tracking is paused right now. Please call the office for your bus.',
             'stop' => 'Your boarding stop', 'date' => 'Travel date', 'bus' => 'Bus', 'pnr' => 'Ticket', 'route' => 'Route',
             'notLive' => 'The bus is not live yet', 'notLiveSub' => 'We show the position only when the driver\'s phone is sending it. Check again closer to departure.',
             'live' => 'The bus is on the road', 'eta' => 'about %1$d min to %2$s', 'km' => '%s km away', 'passed' => 'The bus has passed your stop — call the office if you missed it.',
             'onWay' => 'On the way to %s', 'onWayEta' => 'about %1$s · %2$s km to go', 'onWayKm' => '%s km to go',
             'lastKnown' => 'Last seen near %2$s at %1$s (%3$d min ago) — not live', 'gone' => 'The bus has left. Its position is not being sent right now.', 'mapsLast' => 'Last known place in Google Maps',
             'lastSeen' => 'Last seen at %1$s (%2$d min ago) — not live', 'offline' => 'No new update since %s — check the internet on this phone. Not live.', 'istNote' => 'All times are India time (IST). Nepal time = IST + 15 min.',
             'arrived' => 'The bus has arrived', 'cancelled' => 'This trip is cancelled — the office will contact you.', 'delay' => 'Running %d min late',
             'share' => 'Share with family on WhatsApp', 'shareText' => 'Follow my bus live (S Hari Global):', 'maps' => 'Open in Google Maps', 'call' => 'Call the office',
             'updated' => 'Updated %s ago', 'refresh' => 'Refreshes by itself every 15 s', 'ticketOnly' => 'Ticket not confirmed — the bus cannot be followed yet.',
             'onRoad' => 'Time on the road', 'running' => 'On the road for %s', 'pickIn' => 'Your pickup in', 'pickAt' => 'Pickup: %1$s · %2$s', 'toStop' => 'Your stop', 'toDest' => 'To %s',
             'gps' => 'Live GPS', 'tt' => 'As per timetable', 'journey' => 'Full journey', 'places' => '%1$d stops · %2$d halts', 'you' => 'You board here', 'youOff' => 'You get off here',
             'near' => 'near %s', 'mins' => '%d min', 'hrs' => '%d h', 'hm' => '%1$d h %2$d min', 'dd' => '%d d', 'liveB' => 'LIVE', 'kmOf' => '%1$s of %2$s km', 'next' => 'Next', 'done' => 'Passed',
             'approxNote' => '≈ approximate: the crew picks the exact dhaba / hotel and traffic changes the times.', 'ttNote' => 'No live GPS right now — the times and the bar follow the timetable, not the bus’s real position.',
             'border' => 'India–Nepal border', 'across' => 'Nepalgunj is across the border, in Nepal', 'arrive' => 'Arrival time being confirmed',
             'leftSub' => 'The coach has started its run, but its live position is not being sent right now. The times below follow the timetable.',
             'ttTitle' => 'As per timetable the bus is on its way — not live on GPS right now', 'showMap' => 'Show the bus on the map', 'mapSub' => 'The real road route · opens only when you tap (uses some data)', 'mapLoading' => 'Opening the map…', 'mapFail' => 'The map could not open. The times above are still right.', 'mapNoPick' => 'Your pickup is not marked on the map yet.', 'mapLast' => 'Last seen %s', 'mapNotLive' => 'Bus not live', 'mapFit' => 'Bus + my stop',
             /* Map Wave 2 (1 Dec 2026): map types, me -> my pickup, halts and border, follow, full screen (assets/js/track-map.js) */
             'mBase' => 'Map', 'mSat' => 'Satellite', 'mHyb' => 'Hybrid', 'mType' => 'Map type', 'mMe' => 'Where am I?', 'mFollow' => 'Follow the bus', 'mFull' => 'Full screen', 'mClose' => 'Close',
             'meAsk' => 'Finding where you are…', 'meDenied' => 'Location is blocked for this page — allow it in the phone settings, then tap again.', 'meFail' => 'Your position could not be found. Try again in the open.',
             'meNoPick' => 'Your pickup is not on the map yet — call the office for the exact place.', 'mePriv' => 'Your position is used only to find the way to your pickup. It is not saved.',
             'walkTo' => 'On foot to %3$s: %1$s km · about %2$s', 'driveTo' => 'By road to %3$s: %1$s km · about %2$s', 'farTo' => 'You are about %1$s km from your pickup (%2$s) — leave in good time.',
             'atStop' => 'You are at your pickup (%s).', 'wayFail' => 'The way to your pickup could not be found right now.', 'meYou' => 'You',
             'leaveBy' => 'Leave by %1$s — the bus is due in about %2$s (live GPS).', 'leaveTt' => 'Leave by %1$s — pickup at %2$s by the timetable (not live).', 'leaveNow' => 'Leave now — the bus is due in about %s.',
             'offRoad' => '%s km off the usual road — the bus may be on a diversion. Times are approximate.', 'offRoad0' => 'Off the usual road — the bus may be on a diversion. Times are approximate.',
             'weakGps' => 'Your phone’s GPS is weak right now (about %s m) — step into the open and tap again.', 'busy' => 'Too many people asking right now — try again in a minute.',
             'walkFar' => 'On foot it is %s km the long way round, so by road:', 'apx' => '≈', 'haltMin' => '%d min stop', 'ttAt' => 'Timetable %s', 'dayPlus' => '(+%d day)',
             'apxPlace' => 'Approximate place', 'borderId' => 'Keep your ID ready (citizenship / passport).', 'unplaced' => '%d halts are not on the map yet.', 'busIn' => 'Bus in ~%s',
             /* map3 (#10): why it is late (WhereIs::delayWhy) */
             'why' => ['traffic' => 'Traffic jam', 'border' => 'Border check', 'police' => 'Police check', 'weather' => 'Weather', 'road' => 'Bad road',
                       'accident' => 'Accident on the road', 'waiting' => 'Waiting', 'meal' => 'Meal halt', 'tea' => 'Tea halt', 'toilet' => 'Toilet halt',
                       'fuel' => 'Fuel', 'note' => 'Office note', 'haltNow' => 'At a planned halt now (GPS)', 'borderNow' => 'At the border now (GPS)'],
             'whyBy' => ['crew' => 'said by the bus crew', 'office' => 'said by the office', 'counter' => 'said by the office', 'gps' => 'seen by GPS'], 'whyH' => 'Why late:', 'satMe' => 'Satellite stays off while your position is shown — your place is not sent to the picture provider.',
             'hk' => ['breakfast' => 'Breakfast', 'lunch' => 'Lunch', 'dinner' => 'Dinner', 'meal' => 'Meal', 'tea' => 'Tea break', 'fuel' => 'Fuel', 'rest' => 'Rest', 'border' => 'Border'],
             /* journey1 (owner 30 Nov): the "Simple journey" screen (assets/js/track-simple.js) - short words */
             'sx' => ['simple' => 'Simple', 'details' => 'Details', 'modeH' => 'Simple journey', 'now' => 'Now',
                      'notLeft' => 'The bus has not left yet', 'comesAt' => 'The bus comes to %2$s at %1$s (timetable)',
                      'minsAway' => 'About %s to your stop · live GPS', 'nearNow' => 'The bus is near %s now',
                      'atHalt' => 'The bus has stopped near %1$s — %2$s', 'ttNow' => 'By the timetable the bus should be near %s — not live',
                      'toDrop' => 'About %2$s to %1$s', 'late' => '%s late', 'byOffice' => 'office update', 'estimate' => 'estimate',
                      'nextStop' => 'Next place', 'nextHaltH' => 'Next halt', 'haltFor' => 'stops about %s', 'haltNow' => 'Stopped here now',
                      'haltGps' => 'about %s away · GPS', 'haltTt' => '≈ %s (estimate)', 'route' => 'Places on the way',
                      'busHere' => 'The bus is here · GPS', 'busHereTt' => 'By timetable the bus is about here', 'sat' => 'Satellite view', 'photo' => 'Photo',
                      'borderH' => 'Crossing the border', 'bAt' => 'The bus is at the border now — keep your ID ready', 'bPassed' => 'Border crossed',
                      'bEta' => 'About %s to the border · GPS', 'bTime' => 'Border ≈ %s (timetable)',
                      'bSteps' => ['Our bus stops at Rupaidiha, on the Indian side. Your drop point is on the ticket.',
                                   'Cross on foot or by e-rickshaw. ID and bags may be checked at the Indian post (SSB) and the Nepal post at Jamunaha.',
                                   'Nepalgunj town is a short ride away — agree the fare before you get in.',
                                   'Nepal time is 15 minutes ahead of Indian time.'],
                      'bStepsIn' => ['Board at our Nepalgunj office at the time on your ticket, else at the Rupaidiha border parking.',
                                     'Carry your citizenship card or passport — ID is checked at the border.',
                                     'Nepal time is 15 minutes ahead of Indian time.'],
                      'picRoad' => 'Road: Nepalgunj office ⇄ Rupaidiha', 'picRup' => 'Rupaidiha bus parking', 'picNpj' => 'Nepalgunj office',
                      'speak' => 'Listen', 'family' => 'Send to family', 'office' => 'Office',
                      'alertsOn' => 'Turn on alerts with sound', 'alertsDone' => 'Alerts on — you will hear when the bus leaves, is late, at halts and at the border',
                      'alertsPage' => 'Sound plays while this page is open', 'alertsDenied' => 'Alerts are blocked on this phone — allow them in the phone settings',
                      'alertsOff' => 'Turn sound off', 'shareEta' => 'Arrives: %s', 'validUntil' => 'This link works until %s', 'saved' => 'Saved info · %s',
                      'departed' => 'The bus has left — the journey has started', 'annNext' => 'Next place: %s', 'annLate' => 'The bus is %s late', 'ok' => 'OK',
                      /* ops1 (owner 30 Nov): announcements a person on the bus / in the office sent (track-simple.js drawAnn) */
                      'annH' => 'Announcement', 'annOld' => 'Earlier',
                      'annBy' => ['crew' => 'Bus crew', 'office' => 'Office', 'counter' => 'Office (counter)'],
                      'ann' => ['meal' => 'Meal stop — the bus halts %s', 'tea' => 'Tea stop — %s', 'toilet' => 'Toilet stop — %s', 'fuel' => 'Fuel stop — %s',
                                'late' => 'The bus is about %s late', 'board_back' => 'Back to the bus — it leaves in %s', 'border' => 'At the border — keep your ID ready',
                                'halt_over' => 'Halt over — the bus is moving', 'custom' => 'Notice'],
                      'ann0' => ['meal' => 'Meal stop', 'tea' => 'Tea stop', 'toilet' => 'Toilet stop', 'fuel' => 'Fuel stop', 'late' => 'The bus is running late',
                                 'board_back' => 'Back to the bus — it is leaving']]],
    'hi' => ['title' => 'मेरी बस कहाँ है?', 'sub' => 'आपके टिकट की लाइव स्थिति', 'notFound' => 'यह लिंक सही नहीं है। हमारे भेजे संदेश से पेज खोलें।',
             'paused' => 'लाइव ट्रैकिंग अभी बंद है। अपनी बस के लिए ऑफ़िस को कॉल करें।',
             'stop' => 'आपका बोर्डिंग स्टॉप', 'date' => 'यात्रा की तारीख', 'bus' => 'बस', 'pnr' => 'टिकट', 'route' => 'रूट',
             'notLive' => 'बस अभी लाइव नहीं है', 'notLiveSub' => 'ड्राइवर का फ़ोन स्थिति भेजेगा तभी दिखेगी। रवानगी के समय के पास फिर देखें।',
             'live' => 'बस रास्ते में है', 'eta' => '%2$s तक लगभग %1$d मिनट', 'km' => '%s किमी दूर', 'passed' => 'बस आपके स्टॉप से निकल चुकी है — छूट गई हो तो ऑफ़िस को कॉल करें।',
             'onWay' => 'बस %s की ओर जा रही है', 'onWayEta' => 'लगभग %1$s · %2$s किमी बाकी', 'onWayKm' => '%s किमी बाकी',
             'lastKnown' => 'आखिरी बार %2$s के पास %1$s बजे दिखी (%3$d मिनट पहले) — लाइव नहीं', 'gone' => 'बस निकल चुकी है। अभी उसकी स्थिति नहीं आ रही।', 'mapsLast' => 'आखिरी जगह Google Maps में',
             'lastSeen' => 'आखिरी बार %1$s बजे दिखी (%2$d मिनट पहले) — लाइव नहीं', 'offline' => '%s के बाद नई जानकारी नहीं आई — इस फ़ोन का इंटरनेट जाँचें। लाइव नहीं।', 'istNote' => 'सभी समय भारतीय समय (IST) हैं · नेपाल का समय = IST + 15 मिनट',
             'arrived' => 'बस पहुँच गई', 'cancelled' => 'यह यात्रा रद्द है — ऑफ़िस आपसे संपर्क करेगा।', 'delay' => '%d मिनट देरी से चल रही है',
             'share' => 'परिवार को WhatsApp पर भेजें', 'shareText' => 'मेरी बस को लाइव देखें (S Hari Global):', 'maps' => 'Google Maps में खोलें', 'call' => 'ऑफ़िस को कॉल करें',
             'updated' => '%s पहले अपडेट', 'refresh' => 'हर 15 सेकंड में खुद रीफ्रेश होता है', 'ticketOnly' => 'टिकट पक्का नहीं है — अभी बस नहीं देखी जा सकती।',
             'onRoad' => 'रास्ते में', 'running' => '%s से रास्ते में', 'pickIn' => 'आपके पिकअप में बाकी', 'pickAt' => 'पिकअप: %1$s · %2$s', 'toStop' => 'आपका स्टॉप', 'toDest' => '%s तक',
             'gps' => 'लाइव GPS', 'tt' => 'समय-सारणी के अनुसार', 'journey' => 'पूरी यात्रा', 'places' => '%1$d स्टॉप · %2$d पड़ाव', 'you' => 'आप यहाँ चढ़ेंगे', 'youOff' => 'आप यहाँ उतरेंगे',
             'near' => '%s के पास', 'mins' => '%d मिनट', 'hrs' => '%d घंटे', 'hm' => '%1$d घंटे %2$d मिनट', 'dd' => '%d दिन', 'liveB' => 'लाइव', 'kmOf' => '%2$s में से %1$s किमी', 'next' => 'अगला', 'done' => 'निकल चुकी',
             'approxNote' => '≈ अनुमानित: ढाबा / होटल चालक दल चुनता है, ट्रैफ़िक से समय बदल सकता है।', 'ttNote' => 'अभी लाइव GPS नहीं — समय और पट्टी समय-सारणी के अनुसार हैं, बस की असली जगह नहीं।',
             'border' => 'भारत–नेपाल सीमा', 'across' => 'सीमा पार Nepalgunj, नेपाल में', 'arrive' => 'पहुँचने का समय पक्का हो रहा है',
             'leftSub' => 'बस अपनी यात्रा पर निकल चुकी है, पर अभी उसकी लाइव जगह नहीं आ रही। नीचे के समय समय-सारणी के अनुसार हैं।',
             'ttTitle' => 'समय-सारणी के अनुसार बस रास्ते में है — अभी लाइव नहीं', 'showMap' => 'बस को नक्शे पर देखें', 'mapSub' => 'सड़क का असली रास्ता · टैप करने पर ही खुलता है (थोड़ा डेटा लगता है)', 'mapLoading' => 'नक्शा खुल रहा है…', 'mapFail' => 'नक्शा नहीं खुला। ऊपर के समय सही हैं।', 'mapNoPick' => 'आपका पिकअप अभी नक्शे पर अंकित नहीं है।', 'mapLast' => 'आखिरी बार %s बजे', 'mapNotLive' => 'बस लाइव नहीं', 'mapFit' => 'बस + मेरा स्टॉप',
             'mBase' => 'नक्शा', 'mSat' => 'सैटेलाइट', 'mHyb' => 'हाइब्रिड', 'mType' => 'नक्शे का प्रकार', 'mMe' => 'मैं कहाँ हूँ?', 'mFollow' => 'बस के साथ चलें', 'mFull' => 'पूरी स्क्रीन', 'mClose' => 'बंद करें',
             'meAsk' => 'आपकी जगह ढूँढ रहे हैं…', 'meDenied' => 'इस पेज के लिए लोकेशन बंद है — फ़ोन की सेटिंग में चालू करें, फिर दोबारा टैप करें।', 'meFail' => 'आपकी जगह नहीं मिली। खुली जगह पर फिर कोशिश करें।',
             'meNoPick' => 'आपका पिकअप अभी नक्शे पर नहीं है — सही जगह के लिए ऑफ़िस को कॉल करें।', 'mePriv' => 'आपकी जगह सिर्फ़ पिकअप तक का रास्ता ढूँढने में लगती है। इसे सेव नहीं किया जाता।',
             'walkTo' => '%3$s तक पैदल: %1$s किमी · लगभग %2$s', 'driveTo' => '%3$s तक सड़क से: %1$s किमी · लगभग %2$s', 'farTo' => 'आप अपने पिकअप (%2$s) से लगभग %1$s किमी दूर हैं — समय से निकलें।',
             'atStop' => 'आप अपने पिकअप (%s) पर हैं।', 'wayFail' => 'अभी पिकअप तक का रास्ता नहीं मिला।', 'meYou' => 'आप',
             'leaveBy' => '%1$s तक निकलें — बस लगभग %2$s में आएगी (लाइव GPS)।', 'leaveTt' => '%1$s तक निकलें — समय-सारणी के अनुसार पिकअप %2$s (लाइव नहीं)।', 'leaveNow' => 'अभी निकलें — बस लगभग %s में आएगी।',
             'offRoad' => 'सामान्य रास्ते से %s किमी दूर — बस दूसरे रास्ते पर हो सकती है। समय अनुमानित हैं।', 'offRoad0' => 'बस सामान्य रास्ते से हटकर है — दूसरे रास्ते पर हो सकती है। समय अनुमानित हैं।',
             'weakGps' => 'आपके फ़ोन का GPS अभी कमज़ोर है (लगभग %s मीटर) — खुली जगह पर जाकर फिर टैप करें।', 'busy' => 'अभी बहुत लोग पूछ रहे हैं — एक मिनट बाद फिर कोशिश करें।',
             'walkFar' => 'पैदल घूमकर %s किमी पड़ता है, इसलिए सड़क से:', 'apx' => '≈', 'haltMin' => '%d मिनट रुकेगी', 'ttAt' => 'समय-सारणी %s', 'dayPlus' => '(+%d दिन)',
             'apxPlace' => 'अनुमानित जगह', 'borderId' => 'पहचान पत्र (नागरिकता / पासपोर्ट) तैयार रखें।', 'unplaced' => '%d पड़ाव अभी नक्शे पर नहीं हैं।', 'busIn' => 'बस ~%s में',
             'why' => ['traffic' => 'ट्रैफिक जाम', 'border' => 'बॉर्डर जांच', 'police' => 'पुलिस जांच', 'weather' => 'मौसम', 'road' => 'रास्ता खराब',
                       'accident' => 'रास्ते में दुर्घटना', 'waiting' => 'इंतजार', 'meal' => 'खाने का पड़ाव', 'tea' => 'चाय का पड़ाव', 'toilet' => 'शौचालय पड़ाव',
                       'fuel' => 'ईंधन', 'note' => 'ऑफ़िस की सूचना', 'haltNow' => 'अभी तय पड़ाव पर (GPS)', 'borderNow' => 'अभी बॉर्डर पर (GPS)'],
             'whyBy' => ['crew' => 'बस स्टाफ ने बताया', 'office' => 'ऑफ़िस ने बताया', 'counter' => 'ऑफ़िस ने बताया', 'gps' => 'GPS से'], 'whyH' => 'देरी का कारण:', 'satMe' => 'आपकी जगह दिखाते समय सैटेलाइट बंद रहता है — आपकी जगह तस्वीर देने वाली कंपनी को नहीं भेजी जाती।',
             'hk' => ['breakfast' => 'नाश्ता', 'lunch' => 'दोपहर का खाना', 'dinner' => 'रात का खाना', 'meal' => 'खाना', 'tea' => 'चाय ब्रेक', 'fuel' => 'ईंधन', 'rest' => 'आराम', 'border' => 'सीमा'],
             'sx' => ['simple' => 'आसान', 'details' => 'पूरी जानकारी', 'modeH' => 'आसान यात्रा', 'now' => 'अभी',
                      'notLeft' => 'बस अभी निकली नहीं है', 'comesAt' => '%2$s पर बस %1$s बजे आएगी (समय-सारणी)',
                      'minsAway' => 'आपके स्टॉप तक लगभग %s · लाइव GPS', 'nearNow' => 'बस अभी %s के पास है',
                      'atHalt' => 'बस %1$s के पास रुकी है — %2$s', 'ttNow' => 'समय-सारणी के अनुसार बस %s के पास होनी चाहिए — लाइव नहीं',
                      'toDrop' => '%1$s पहुँचने में लगभग %2$s', 'late' => '%s देरी', 'byOffice' => 'ऑफ़िस की जानकारी', 'estimate' => 'अनुमान',
                      'nextStop' => 'अगली जगह', 'nextHaltH' => 'अगला पड़ाव', 'haltFor' => 'लगभग %s रुकेगी', 'haltNow' => 'अभी यहाँ रुकी है',
                      'haltGps' => 'लगभग %s दूर · GPS', 'haltTt' => '≈ %s बजे (अनुमान)', 'route' => 'रास्ते की जगहें',
                      'busHere' => 'बस यहाँ है · GPS', 'busHereTt' => 'समय-सारणी के अनुसार बस लगभग यहाँ', 'sat' => 'सैटेलाइट तस्वीर', 'photo' => 'फ़ोटो',
                      'borderH' => 'बॉर्डर पार करने का तरीका', 'bAt' => 'बस अभी बॉर्डर पर है — पहचान पत्र तैयार रखें', 'bPassed' => 'बॉर्डर पार हो गया',
                      'bEta' => 'बॉर्डर पहुँचने में लगभग %s · GPS', 'bTime' => 'बॉर्डर ≈ %s बजे (समय-सारणी)',
                      'bSteps' => ['हमारी बस भारतीय तरफ़ रूपईडीहा में रुकती है। उतरने की जगह टिकट पर लिखी है।',
                                   'पैदल या ई-रिक्शा से बॉर्डर पार करें। भारतीय चौकी (SSB) और नेपाल की जमुनाहा चौकी पर ID और सामान की जाँच हो सकती है।',
                                   'नेपालगंज शहर पास है — बैठने से पहले किराया तय करें।',
                                   'नेपाल का समय भारत से 15 मिनट आगे है।'],
                      'bStepsIn' => ['टिकट पर लिखे समय पर हमारे नेपालगंज ऑफ़िस से चढ़ें, नहीं तो रूपईडीहा बॉर्डर पार्किंग से।',
                                     'नागरिकता या पासपोर्ट साथ रखें — बॉर्डर पर पहचान पत्र जाँचा जाता है।',
                                     'नेपाल का समय भारत से 15 मिनट आगे है।'],
                      'picRoad' => 'नेपालगंज ऑफ़िस ⇄ रूपईडीहा रास्ता', 'picRup' => 'रूपईडीहा बस पार्किंग', 'picNpj' => 'नेपालगंज ऑफ़िस',
                      'speak' => 'सुनिए', 'family' => 'परिवार को भेजें', 'office' => 'ऑफ़िस',
                      'alertsOn' => 'सूचना चालू करें · आवाज़ के साथ', 'alertsDone' => 'सूचना चालू — बस निकलने, देरी, पड़ाव और बॉर्डर पर आवाज़ आएगी',
                      'alertsPage' => 'यह पेज खुला रहने पर आवाज़ आएगी', 'alertsDenied' => 'इस फ़ोन ने सूचना रोकी है — फ़ोन की सेटिंग में चालू करें',
                      'alertsOff' => 'आवाज़ बंद करें', 'shareEta' => 'पहुँचेगी: %s', 'validUntil' => 'यह लिंक %s तक चलेगा', 'saved' => 'सेव की गई जानकारी · %s',
                      'departed' => 'बस निकल गई — यात्रा शुरू हो गई', 'annNext' => 'अगली जगह: %s', 'annLate' => 'बस %s देरी से है', 'ok' => 'ठीक है',
                      'annH' => 'सूचना', 'annOld' => 'पहले की',
                      'annBy' => ['crew' => 'बस स्टाफ़', 'office' => 'ऑफ़िस', 'counter' => 'ऑफ़िस (काउंटर)'],
                      'ann' => ['meal' => 'भोजन विराम — बस %s रुकेगी', 'tea' => 'चाय विराम — %s', 'toilet' => 'शौचालय विराम — %s', 'fuel' => 'ईंधन विराम — %s',
                                'late' => 'बस करीब %s देर से है', 'board_back' => 'बस में लौटें — %s में चलेगी', 'border' => 'बॉर्डर पहुँच गए — ID तैयार रखें',
                                'halt_over' => 'विराम खत्म — बस चल रही है', 'custom' => 'सूचना'],
                      'ann0' => ['meal' => 'भोजन विराम', 'tea' => 'चाय विराम', 'toilet' => 'शौचालय विराम', 'fuel' => 'ईंधन विराम', 'late' => 'बस देर से चल रही है',
                                 'board_back' => 'बस में लौटें — बस चलने वाली है']]],
    'ne' => ['title' => 'मेरो बस कहाँ छ?', 'sub' => 'तपाईंको टिकटको लाइभ स्थिति', 'notFound' => 'यो लिङ्क मिलेन। हामीले पठाएको सन्देशबाट पेज खोल्नुहोस्।',
             'paused' => 'लाइभ ट्र्याकिङ अहिले बन्द छ। आफ्नो बसका लागि कार्यालयलाई फोन गर्नुहोस्।',
             'stop' => 'तपाईं चढ्ने ठाउँ', 'date' => 'यात्राको मिति', 'bus' => 'बस', 'pnr' => 'टिकट', 'route' => 'रुट',
             'notLive' => 'बस अहिले लाइभ छैन', 'notLiveSub' => 'ड्राइभरको फोनले स्थिति पठाएपछि मात्र देखिन्छ। छुट्ने समय नजिक फेरि हेर्नुहोस्।',
             'live' => 'बस बाटोमा छ', 'eta' => '%2$s सम्म करिब %1$d मिनेट', 'km' => '%s किमी टाढा', 'passed' => 'बस तपाईंको स्टपबाट अगाडि गइसक्यो — छुटेको भए कार्यालयलाई फोन गर्नुहोस्।',
             'onWay' => 'बस %s तर्फ जाँदैछ', 'onWayEta' => 'करिब %1$s · %2$s किमी बाँकी', 'onWayKm' => '%s किमी बाँकी',
             'lastKnown' => 'अन्तिम पटक %2$s नजिक %1$s बजे देखियो (%3$d मिनेट अघि) — लाइभ होइन', 'gone' => 'बस छुटिसक्यो। अहिले यसको स्थिति आइरहेको छैन।', 'mapsLast' => 'अन्तिम ठाउँ Google Maps मा',
             'lastSeen' => 'अन्तिम पटक %1$s बजे देखियो (%2$d मिनेट अघि) — लाइभ होइन', 'offline' => '%s पछि नयाँ जानकारी आएको छैन — यो फोनको इन्टरनेट जाँच्नुहोस्। लाइभ होइन।', 'istNote' => 'सबै समय भारतीय समय (IST) हुन् · नेपाली समय = IST + १५ मिनेट',
             'arrived' => 'बस पुग्यो', 'cancelled' => 'यो यात्रा रद्द भयो — कार्यालयले सम्पर्क गर्नेछ।', 'delay' => '%d मिनेट ढिलो चलिरहेको छ',
             'share' => 'परिवारलाई WhatsApp मा पठाउनुहोस्', 'shareText' => 'मेरो बस लाइभ हेर्नुहोस् (S Hari Global):', 'maps' => 'Google Maps मा खोल्नुहोस्', 'call' => 'कार्यालयलाई फोन',
             'updated' => '%s अघि अपडेट', 'refresh' => 'हरेक १५ सेकेन्डमा आफैँ रिफ्रेस हुन्छ', 'ticketOnly' => 'टिकट पक्का भएको छैन — अहिले बस हेर्न मिल्दैन।',
             'onRoad' => 'बाटोमा', 'running' => '%s देखि बाटोमा', 'pickIn' => 'तपाईंको पिकअपमा बाँकी', 'pickAt' => 'पिकअप: %1$s · %2$s', 'toStop' => 'तपाईंको स्टप', 'toDest' => '%s सम्म',
             'gps' => 'लाइभ GPS', 'tt' => 'समय तालिका अनुसार', 'journey' => 'पूरा यात्रा', 'places' => '%1$d स्टप · %2$d विश्राम', 'you' => 'तपाईं यहाँ चढ्नुहुन्छ', 'youOff' => 'तपाईं यहाँ ओर्लनुहुन्छ',
             'near' => '%s नजिक', 'mins' => '%d मिनेट', 'hrs' => '%d घण्टा', 'hm' => '%1$d घण्टा %2$d मिनेट', 'dd' => '%d दिन', 'liveB' => 'लाइभ', 'kmOf' => '%2$s मध्ये %1$s किमी', 'next' => 'अर्को', 'done' => 'पार भयो',
             'approxNote' => '≈ अनुमानित: ढाबा / होटल चालक दलले छान्छ, ट्राफिकले समय फरक पर्न सक्छ।', 'ttNote' => 'अहिले लाइभ GPS छैन — समय र पट्टी समय तालिका अनुसार हुन्, बसको वास्तविक स्थिति होइन।',
             'border' => 'भारत–नेपाल सीमा', 'across' => 'सीमापारि Nepalgunj, नेपालमा', 'arrive' => 'पुग्ने समय पक्का हुँदैछ',
             'leftSub' => 'बस यात्रामा निस्किसकेको छ, तर अहिले यसको लाइभ स्थिति आइरहेको छैन। तलका समय समय तालिका अनुसार हुन्।',
             'ttTitle' => 'समय तालिका अनुसार बस बाटोमा छ — अहिले लाइभ छैन', 'showMap' => 'बसलाई नक्सामा हेर्नुहोस्', 'mapSub' => 'सडकको वास्तविक बाटो · थिचेपछि मात्र खुल्छ (अलिकति डाटा लाग्छ)', 'mapLoading' => 'नक्सा खुल्दैछ…', 'mapFail' => 'नक्सा खुलेन। माथिका समय सही छन्।', 'mapNoPick' => 'तपाईंको पिकअप अझै नक्सामा चिन्ह लगाइएको छैन।', 'mapLast' => 'अन्तिम पटक %s बजे', 'mapNotLive' => 'बस लाइभ छैन', 'mapFit' => 'बस + मेरो स्टप',
             'mBase' => 'नक्सा', 'mSat' => 'स्याटेलाइट', 'mHyb' => 'हाइब्रिड', 'mType' => 'नक्साको प्रकार', 'mMe' => 'म कहाँ छु?', 'mFollow' => 'बससँगै हेर्नुहोस्', 'mFull' => 'पूरा स्क्रिन', 'mClose' => 'बन्द गर्नुहोस्',
             'meAsk' => 'तपाईं कहाँ हुनुहुन्छ खोज्दैछ…', 'meDenied' => 'यो पेजलाई लोकेसन बन्द छ — फोनको सेटिङमा खोलेर फेरि थिच्नुहोस्।', 'meFail' => 'तपाईंको स्थान भेटिएन। खुला ठाउँमा फेरि प्रयास गर्नुहोस्।',
             'meNoPick' => 'तपाईंको पिकअप अझै नक्सामा छैन — ठ्याक्कै ठाउँका लागि कार्यालयमा फोन गर्नुहोस्।', 'mePriv' => 'तपाईंको स्थान पिकअपसम्मको बाटो खोज्न मात्र प्रयोग हुन्छ। यो सेभ गरिँदैन।',
             'walkTo' => '%3$s सम्म हिँडेर: %1$s किमी · करिब %2$s', 'driveTo' => '%3$s सम्म सडकबाट: %1$s किमी · करिब %2$s', 'farTo' => 'तपाईं आफ्नो पिकअप (%2$s) बाट करिब %1$s किमी टाढा हुनुहुन्छ — समयमै निस्कनुहोस्।',
             'atStop' => 'तपाईं आफ्नो पिकअप (%s) मा हुनुहुन्छ।', 'wayFail' => 'अहिले पिकअपसम्मको बाटो भेटिएन।', 'meYou' => 'तपाईं',
             'leaveBy' => '%1$s भित्र निस्कनुहोस् — बस करिब %2$s मा आउँछ (लाइभ GPS)।', 'leaveTt' => '%1$s भित्र निस्कनुहोस् — समय तालिका अनुसार पिकअप %2$s (लाइभ होइन)।', 'leaveNow' => 'अहिले नै निस्कनुहोस् — बस करिब %s मा आउँछ।',
             'offRoad' => 'सामान्य बाटोबाट %s किमी टाढा — बस अर्को बाटो हुँदै हुन सक्छ। समय अनुमानित हुन्।', 'offRoad0' => 'बस सामान्य बाटोभन्दा बाहिर छ — अर्को बाटो हुँदै हुन सक्छ। समय अनुमानित हुन्।',
             'weakGps' => 'तपाईंको फोनको GPS अहिले कमजोर छ (करिब %s मिटर) — खुला ठाउँमा गएर फेरि थिच्नुहोस्।', 'busy' => 'अहिले धेरैले सोधिरहेका छन् — एक मिनेटपछि फेरि प्रयास गर्नुहोस्।',
             'walkFar' => 'हिँडेर घुमेर %s किमी पर्छ, त्यसैले सडकबाट:', 'apx' => '≈', 'haltMin' => '%d मिनेट रोकिन्छ', 'ttAt' => 'समय तालिका %s', 'dayPlus' => '(+%d दिन)',
             'apxPlace' => 'अनुमानित ठाउँ', 'borderId' => 'परिचयपत्र (नागरिकता / पासपोर्ट) तयार राख्नुहोस्।', 'unplaced' => '%d विश्राम अझै नक्सामा छैनन्।', 'busIn' => 'बस ~%s मा',
             'why' => ['traffic' => 'ट्राफिक जाम', 'border' => 'बोर्डर जाँच', 'police' => 'प्रहरी जाँच', 'weather' => 'मौसम', 'road' => 'बाटो खराब',
                       'accident' => 'बाटोमा दुर्घटना', 'waiting' => 'पर्खाइ', 'meal' => 'खाना बिसौनी', 'tea' => 'चिया बिसौनी', 'toilet' => 'शौचालय बिसौनी',
                       'fuel' => 'इन्धन', 'note' => 'कार्यालयको सूचना', 'haltNow' => 'अहिले तोकिएको बिसौनीमा (GPS)', 'borderNow' => 'अहिले बोर्डरमा (GPS)'],
             'whyBy' => ['crew' => 'बस स्टाफले भन्यो', 'office' => 'कार्यालयले भन्यो', 'counter' => 'कार्यालयले भन्यो', 'gps' => 'GPS ले देख्यो'], 'whyH' => 'ढिलाइको कारण:', 'satMe' => 'तपाईंको स्थान देखाउँदा स्याटेलाइट बन्द रहन्छ — तपाईंको ठाउँ तस्बिर दिने कम्पनीलाई पठाइँदैन।',
             'hk' => ['breakfast' => 'नास्ता', 'lunch' => 'दिउँसोको खाना', 'dinner' => 'बेलुकाको खाना', 'meal' => 'खाना', 'tea' => 'चिया ब्रेक', 'fuel' => 'इन्धन', 'rest' => 'आराम', 'border' => 'सीमा'],
             'sx' => ['simple' => 'सजिलो', 'details' => 'पूरा विवरण', 'modeH' => 'सजिलो यात्रा', 'now' => 'अहिले',
                      'notLeft' => 'बस अझै छुटेको छैन', 'comesAt' => '%2$s मा बस %1$s बजे आउँछ (समय तालिका)',
                      'minsAway' => 'तपाईंको स्टपसम्म करिब %s · लाइभ GPS', 'nearNow' => 'बस अहिले %s नजिक छ',
                      'atHalt' => 'बस %1$s नजिक रोकिएको छ — %2$s', 'ttNow' => 'समय तालिका अनुसार बस %s नजिक हुनुपर्ने — लाइभ होइन',
                      'toDrop' => '%1$s पुग्न करिब %2$s', 'late' => '%s ढिलो', 'byOffice' => 'कार्यालयको जानकारी', 'estimate' => 'अनुमान',
                      'nextStop' => 'अर्को ठाउँ', 'nextHaltH' => 'अर्को बिसौनी', 'haltFor' => 'करिब %s रोकिन्छ', 'haltNow' => 'अहिले यहाँ रोकिएको छ',
                      'haltGps' => 'करिब %s टाढा · GPS', 'haltTt' => '≈ %s बजे (अनुमान)', 'route' => 'बाटोका ठाउँहरू',
                      'busHere' => 'बस यहाँ छ · GPS', 'busHereTt' => 'समय तालिका अनुसार बस करिब यहाँ', 'sat' => 'उपग्रह तस्बिर', 'photo' => 'फोटो',
                      'borderH' => 'बोर्डर पार गर्ने तरिका', 'bAt' => 'बस अहिले बोर्डरमा छ — परिचयपत्र तयार राख्नुहोस्', 'bPassed' => 'बोर्डर पार भयो',
                      'bEta' => 'बोर्डर पुग्न करिब %s · GPS', 'bTime' => 'बोर्डर ≈ %s बजे (समय तालिका)',
                      'bSteps' => ['हाम्रो बस भारततर्फ रुपैडिहामा रोकिन्छ। ओर्लने ठाउँ टिकटमा लेखिएको छ।',
                                   'पैदल वा ई-रिक्सामा बोर्डर पार गर्नुहोस्। भारतीय चौकी (SSB) र नेपालको जमुनाहा चौकीमा परिचयपत्र र झोला जाँच हुन सक्छ।',
                                   'नेपालगञ्ज बजार नजिकै छ — चढ्नुअघि भाडा तय गर्नुहोस्।',
                                   'नेपालको समय भारतभन्दा १५ मिनेट अगाडि छ।'],
                      'bStepsIn' => ['टिकटमा लेखिएको समयमा हाम्रो नेपालगञ्ज कार्यालयबाट चढ्नुहोस्, नभए रुपैडिहा बोर्डर पार्किङबाट।',
                                     'नागरिकता वा पासपोर्ट साथमा राख्नुहोस् — बोर्डरमा परिचयपत्र जाँच हुन्छ।',
                                     'नेपालको समय भारतभन्दा १५ मिनेट अगाडि छ।'],
                      'picRoad' => 'नेपालगञ्ज कार्यालय ⇄ रुपैडिहा बाटो', 'picRup' => 'रुपैडिहा बस पार्किङ', 'picNpj' => 'नेपालगञ्ज कार्यालय',
                      'speak' => 'सुन्नुहोस्', 'family' => 'परिवारलाई पठाउनुहोस्', 'office' => 'कार्यालय',
                      'alertsOn' => 'सूचना खोल्नुहोस् · आवाजसहित', 'alertsDone' => 'सूचना खुल्यो — बस छुट्दा, ढिलो हुँदा, बिसौनी र बोर्डरमा आवाज आउँछ',
                      'alertsPage' => 'यो पेज खुला हुँदा आवाज आउँछ', 'alertsDenied' => 'यो फोनले सूचना रोकेको छ — फोनको सेटिङमा गएर खोल्नुहोस्',
                      'alertsOff' => 'आवाज बन्द गर्नुहोस्', 'shareEta' => 'पुग्ने: %s', 'validUntil' => 'यो लिङ्क %s सम्म चल्छ', 'saved' => 'सेभ गरिएको जानकारी · %s',
                      'departed' => 'बस छुट्यो — यात्रा सुरु भयो', 'annNext' => 'अर्को ठाउँ: %s', 'annLate' => 'बस %s ढिलो छ', 'ok' => 'ठिक छ',
                      'annH' => 'सूचना', 'annOld' => 'पहिलेका',
                      'annBy' => ['crew' => 'बस स्टाफ', 'office' => 'कार्यालय', 'counter' => 'कार्यालय (काउन्टर)'],
                      'ann' => ['meal' => 'खाना बिसौनी — बस %s रोकिन्छ', 'tea' => 'चिया बिसौनी — %s', 'toilet' => 'शौचालय बिसौनी — %s', 'fuel' => 'इन्धन भर्दै — %s',
                                'late' => 'बस करिब %s ढिला छ', 'board_back' => 'बसमा फर्कनुहोस् — %sमा हिँड्छ', 'border' => 'बोर्डर आइपुग्यौं — परिचयपत्र तयार राख्नुहोस्',
                                'halt_over' => 'बिसौनी सकियो — बस हिँड्दैछ', 'custom' => 'सूचना'],
                      'ann0' => ['meal' => 'खाना बिसौनी', 'tea' => 'चिया बिसौनी', 'toilet' => 'शौचालय बिसौनी', 'fuel' => 'इन्धन भर्दै', 'late' => 'बस ढिला चल्दैछ',
                                 'board_back' => 'बसमा फर्कनुहोस् — बस हिँड्दैछ']]],
][$lang];

$e       = static fn(?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$company = Settings::getString('company_name', APP_NAME);
$phone   = Settings::officePhone();
/* The tracker's OWN key (8 Oct 2026, D7-11): the family share link and the
   language links carry Ticket::trackToken, never the download key — even
   when this page was opened from an older link that carried it — so a
   forwarded link can watch the bus and cannot download the ticket. */
$tok     = $authed ? Ticket::trackToken($pnr) : $token;
$self    = appUrl('track.php?pnr=' . urlencode($pnr) . '&k=' . urlencode($tok));
$going = ['n' => 0, 'seats' => ''];
if ($authed && !empty($booking['id'])) {
    try {
        require_once INCLUDE_PATH . '/seats.php';
        $gl = Database::fetchAll('SELECT p.seat_no, l.schedule_id FROM booking_passengers p JOIN booking_legs l ON l.id = p.leg_id WHERE p.booking_id = :b ORDER BY p.leg_id, p.id', ['b' => (int) $booking['id']]);
        $gl = array_filter($gl, static fn(array $r): bool => $r['schedule_id'] === $gl[0]['schedule_id']);
        $coach = $gl !== [] ? Seats::coachForSchedule((int) $gl[0]['schedule_id']) : 'sleeper';
        $going = ['n' => count($gl), 'seats' => implode(', ', array_filter(array_map(static fn(array $r): string => (string) $r['seat_no'] !== '' ? Seats::displayLabel((string) $r['seat_no'], $coach, (string) (($booking['booking_mode'] ?? '') ?: ($coach === 'seater' ? 'seater' : 'sharing'))) : '', $gl)))];
    } catch (Throwable $x) {
        Logger::warning('track: party not read', ['e' => $x->getMessage()]);
    }
}
$shareUrl = 'https://wa.me/?text=' . rawurlencode($T['shareText'] . ' ' . $self);

/* One headline per state, decided here so the page and its refresh agree.
   The ETA templates are positional (%1$d minutes, %2$s stop): the Hindi and
   Nepali sentences put the stop first and used to print "25 तक लगभग 0 मिनट". */
$head = ['icon' => '🚌', 'title' => $T['notLive'], 'sub' => $T['notLiveSub'], 'tone' => 'muted'];
$meta = $T['refresh'];
if ($authed && $status !== null) {
    $st   = (string) $status['state'];
    // "Left" only once THIS passenger's own pickup time has come (review, 8 Oct 2026).
    $gone = !empty($status['pickupPassed'])
        && (in_array($st, ['departed', 'on_route'], true) || (string) ($status['tripStatus'] ?? '') === 'departed');
    if (($booking['status'] ?? '') !== 'confirmed') {
        $head = ['icon' => '⏳', 'title' => $T['ticketOnly'], 'sub' => '', 'tone' => 'muted'];
    } elseif ($st === 'cancelled') {
        $head = ['icon' => '❌', 'title' => $T['cancelled'], 'sub' => '', 'tone' => 'bad'];
    } elseif (in_array($st, ['arrived', 'completed'], true)) {
        $head = ['icon' => '🏁', 'title' => $T['arrived'], 'sub' => '', 'tone' => 'ok'];
    } elseif (!empty($status['live'])) {
        if (!empty($status['onBoard'])) {
            // 21 Oct 2026: past the pickup and plausibly aboard - on the way to THEIR drop.
            $dur = static fn(int $m): string => $m < 60 ? sprintf($T['mins'], $m) : ($m % 60 ? sprintf($T['hm'], intdiv($m, 60), $m % 60) : sprintf($T['hrs'], intdiv($m, 60)));
            $kmTxt = (float) ($status['dropKm'] ?? 0) >= 100 ? (string) round((float) $status['dropKm']) : (string) ($status['dropKm'] ?? '');   // 1155 km, 42.5 km
            $head = ['icon' => '🚌', 'title' => sprintf($T['onWay'], (string) $status['drop']),
                     'sub'  => ($status['dropEtaMin'] ?? null) !== null ? sprintf($T['onWayEta'], $dur((int) $status['dropEtaMin']), $kmTxt)
                             : (($status['dropKm'] ?? null) !== null ? sprintf($T['onWayKm'], $kmTxt) : ''),
                     'tone' => 'ok'];
        } elseif (!empty($status['passed'])) {
            $head = ['icon' => '⚠️', 'title' => $T['passed'], 'sub' => '', 'tone' => 'warn'];
        } elseif (!empty($status['notLeft']) && isset($T['sx']['notLeft'])) {
            /* map3 (#7): still at its start before the departure - the timetable time, not a countdown */
            $due = (int) ($status['pickupTs'] ?? 0) + (int) ($status['delayMin'] ?? 0) * 60;
            $head = ['icon' => '🅿️', 'title' => $T['sx']['notLeft'],
                     'sub'  => $due > 0 && isset($T['sx']['comesAt']) ? sprintf($T['sx']['comesAt'], date('H:i', $due), (string) $status['stop']) : '', 'tone' => 'muted'];
        } else {
            $head = ['icon' => '📍', 'title' => $T['live'],
                     'sub'  => $status['etaMin'] !== null ? sprintf($T['eta'], (int) $status['etaMin'], (string) $status['stop']) . ' · ' . sprintf($T['km'], (string) $status['km']) : '',
                     'tone' => 'ok'];
        }
        if (($status['fixAge'] ?? null) !== null) {
            $fa   = (int) $status['fixAge'];
            $meta = sprintf($T['updated'], $fa < 60 ? $fa . ' s' : (int) round($fa / 60) . ' min');
        }
    } elseif (!empty($status['lastKnown'])) {
        // D7-06: a GPS gap mid-journey — where it was last seen, never "not live yet".
        // 26 Nov 2026 (fx1): no stop name to print (a route without placed stops) = "last seen at HH:MM", never "near  at".
        $head = ['icon' => '⏸', 'title' => (string) ($status['lastStop'] ?? '') !== ''
                     ? sprintf($T['lastKnown'], (string) $status['lastAt'], (string) $status['lastStop'], (int) $status['lastAgeMin'])
                     : sprintf($T['lastSeen'], (string) $status['lastAt'], (int) $status['lastAgeMin']),
                 'sub' => $gone ? $T['gone'] : '', 'tone' => 'muted'];
    } elseif ((int) ($status['delayMin'] ?? 0) > 0) {
        $head = ['icon' => '⏰', 'title' => sprintf($T['delay'], (int) $status['delayMin']), 'sub' => (string) ($status['delayNote'] ?? ''), 'tone' => 'warn'];
    } elseif ($gone) {
        $head = ['icon' => '🚌', 'title' => $T['gone'], 'sub' => '', 'tone' => 'muted'];
    } elseif (($status['runningSinceMin'] ?? null) !== null && $st !== 'cancelled') {
        // 9 Oct 2026: the run has started (passenger's own pickup still ahead) - not "check closer to departure".
        $head['title'] = $T['ttTitle'];
        $head['sub']   = $T['leftSub'];
    }
}

/* The first paint of the live screen (9 Oct 2026): the same answer
   api/whereis.php gives every 15 s, minus what the page never reads, and
   with empty / false / null fields dropped from each timeline row so the
   page stays light on a 2G phone. */
$slim = null;
if ($authed && $status !== null) {
    $slim = array_diff_key($status, array_flip(['reason', 'label', 'updatedAt', 'pnr', 'bus', 'kmh']));
    $slim['timeline'] = array_map(
        static fn(array $r): array => array_filter($r, static fn($v): bool => $v !== null && $v !== false && $v !== ''),
        (array) ($status['timeline'] ?? [])
    );
}
$stopCnt = 0; $haltCnt = 0;
foreach ((array) ($status['timeline'] ?? []) as $r) {
    if (($r['kind'] ?? '') === 'halt') { $haltCnt++; } else { $stopCnt++; }
}
$routeEnds = explode(' → ', (string) ($status['route'] ?? ''));
/* 20 Oct 2026 (phase 2): the road map is offered only when this route has a
   stored road line (includes/routegeo.php). It costs nothing until tapped. */
$mapLeg = $authed ? WhereIs::leg($booking) : null;
$mapV   = $mapLeg !== null ? (RouteGeo::info($mapLeg['route_id'])['version'] ?? null) : null;
/* map2 (1 Dec 2026): the road map's push channel - ONE departure's coach position, named by a keyed hash
   and given out only here, after the ticket's own door. '' = no hub key / track_push_on 0: the map rides on
   the page's 15 s refresh as before. */
$trkCh  = $mapLeg !== null && $mapV !== null && NavLive::trackPushOn() ? NavLive::trackChannel((int) $mapLeg['schedule_id']) : '';

/* journey1 (owner 30 Nov): "सजिलो यात्रा · Simple journey" for elderly / barely-literate passengers
   (assets/js/track-simple.js). Built ONCE here on the first paint - pictures, border steps, share text,
   push key - so the 15 s poll (api/whereis.php) stays as small as before. Switch track_simple_on = 0:
   the page exactly as before (no toggle, no section, no script). */
$simpleOn    = $authed && $status !== null && Settings::getBool('track_simple_on', true);
$simpleForce = in_array((string) ($_GET['simple'] ?? ''), ['0', '1'], true) ? (string) $_GET['simple'] : '';
$SP = null;
if ($simpleOn) {
    $SP = ['pics' => [], 'border' => null, 'credit' => '', 'shareText' => $T['shareText'], 'self' => $self,
           'tel' => preg_replace('/[^0-9+]/', '', $phone) ?? '', 'until' => '', 'pnr' => $pnr, 'k' => $tok,
           'push' => ['on' => false, 'key' => ''], 'csrf' => '', 'ends' => $routeEnds, 'lang' => $lang,
           'clips' => $lang === 'ne' && is_file(__DIR__ . '/assets/navvoice/ne-leda/index.json') ? '/assets/navvoice/ne-leda/' : '',
           'bus' => '/assets/img/hd/bus-cutout-t.webp?v=20261130e'];
    $picOn = Settings::getBool('track_simple_pics_on', true) && Settings::getBool('home_office_photo_on', true)
        && Settings::getBool('home_office_photo_fallback_on', true);
    $sat = false;
    $rel = static fn(string $p): string => $p === '' ? '' : '/' . ltrim($p, '/');
    try {
        require_once INCLUDE_PATH . '/counterdesk.php';
        require_once INCLUDE_PATH . '/companylocations.php';
        $route = $mapLeg !== null ? Database::fetch('SELECT id, from_city, to_city FROM routes WHERE id = :r', ['r' => $mapLeg['route_id']]) : null;
        $places = CompanyLocations::all();
        /* #5: a picture per stop row - an uploaded photo of our place in that town first, else the stop's
           own saved satellite view, else our office's picture in that town. Halts get none (never invented). */
        if ($picOn && $route !== null) {
            $ids = [];
            foreach (Database::fetchAll('SELECT id, stop_name FROM route_stops WHERE route_id = :r ORDER BY sort_order, id', ['r' => (int) $route['id']]) as $s) {
                $ids[mb_strtolower((string) Boarding::stopDisplay((string) $s['stop_name'])['name'])] ??= (int) $s['id'];
            }
            foreach ((array) ($status['timeline'] ?? []) as $r) {
                $nm = (string) ($r['name'] ?? '');
                if (($r['kind'] ?? '') !== 'stop' || $nm === '' || isset($SP['pics'][$nm])) {
                    continue;
                }
                $town = Boarding::townKey(CounterDesk::townOf($nm));
                $pic = ['', ''];
                foreach ($places as $p) {
                    if (empty($p['show_public']) || $p['kind'] === 'border' || $town === '' || Boarding::townKey((string) $p['town']) !== $town) {
                        continue;
                    }
                    $pp = CounterDesk::placePicture($p);
                    if ($pp[1] === 'photo') { $pic = $pp; break; }
                }
                if ($pic[0] === '' && ($id = $ids[mb_strtolower($nm)] ?? 0) > 0 && ($s = CounterDesk::savedSatellite('locmap_stop_' . $id)) !== '') {
                    $pic = [$s, 'satellite'];
                }
                if ($pic[0] === '') {
                    $pic = CounterDesk::officePictureForTown(CounterDesk::townOf($nm));
                }
                if ($pic[0] !== '') {
                    $SP['pics'][$nm] = [$rel($pic[0]), $pic[1] === 'photo' ? 'photo' : 'satellite'];
                    $sat = $sat || $pic[1] !== 'photo';
                }
            }
        }
        /* #6: border step cards. Going to Nepal = the travel-info.php "At the border" steps; coming from
           Nepal = its {NPJBOARD} line, i.e. TravelGuide::nepalJourney (times from Admin -> Routes, never typed). */
        $hasBorder = false;
        foreach ((array) ($status['timeline'] ?? []) as $r) { $hasBorder = $hasBorder || !empty($r['border']); }
        if ($route !== null && ($hasBorder || Boarding::isNepalTown((string) $route['from_city']) || Boarding::isNepalTown((string) $route['to_city']))) {
            $dir = Boarding::routeDirection($route);
            $npj = null; $rup = null;
            foreach ($places as $p) {
                $where = strtolower($p['town'] . ' ' . $p['name']);
                if ($npj === null && $p['kind'] === 'office' && str_contains($where, 'nepalgunj')) { $npj = $p; }
                if ($rup === null && in_array($p['kind'], ['parking', 'pickup'], true) && str_contains($where, 'rupaidiha')) { $rup = $p; }
            }
            $lmPic = static function (?array $p, string $key): array {
                if ($p === null) { return ['', '']; }
                if (!class_exists('LocationMaps')) { require_once INCLUDE_PATH . '/locationmaps.php'; }
                if (!LocationMaps::satelliteOn()) { return ['', '']; }   // map0: map_satellite_on = 0 links no satellite picture
                $j = json_decode(Settings::getString('locmap_' . (int) $p['id'], ''), true);
                $f = is_array($j) ? (string) ($j[$key] ?? '') : '';
                return $f !== '' && preg_match('#^uploads/locations/(sat|area|route|approach)-[0-9a-f]{16}\.jpg$#', $f) === 1 && is_file(__DIR__ . '/' . $f)
                    ? [$f, 'satellite'] : ['', ''];
            };
            $card = static function (string $text, array $pic, string $cap) use ($picOn, $rel, &$sat): array {
                $c = ['t' => $text];
                if ($picOn && $pic[0] !== '') {
                    $c['pic'] = $rel($pic[0]); $c['kind'] = $pic[1] === 'photo' ? 'photo' : 'satellite'; $c['cap'] = $cap;
                    $sat = $sat || $c['kind'] === 'satellite';
                }
                return $c;
            };
            $road = $lmPic($npj, 'route');
            $steps = [];
            if ($dir === 'toNepal') {
                $b = $T['sx']['bSteps'];
                $steps = [$card('🚌 ' . $b[0], $rup !== null ? CounterDesk::placePicture($rup) : ['', ''], $T['sx']['picRup']),
                          $card('🛂 ' . $b[1], $road, $T['sx']['picRoad']),
                          $card('🛺 ' . $b[2], $npj !== null ? CounterDesk::placePicture($npj) : ['', ''], $T['sx']['picNpj']),
                          $card('🕒 ' . $b[3], ['', ''], '')];
            } else {
                require_once INCLUDE_PATH . '/travelguide.php';
                $jl = TravelGuide::nepalJourney($lang);
                if ($jl !== [] && ($jl['steps'] ?? []) !== []) {
                    foreach ($jl['steps'] as $i => $s) {
                        $pic = str_starts_with($s, '🏢') ? ($npj !== null ? CounterDesk::placePicture($npj) : ['', ''])
                            : (str_starts_with($s, '🛺') ? $road : ($rup !== null ? CounterDesk::placePicture($rup) : ['', '']));
                        $cap = str_starts_with($s, '🏢') ? $T['sx']['picNpj'] : (str_starts_with($s, '🛺') ? $T['sx']['picRoad'] : $T['sx']['picRup']);
                        $steps[] = $card((string) $s, $pic, $cap);
                    }
                    $steps[] = $card('🤝 ' . (string) $jl['one'], ['', ''], '');
                    $steps[] = $card('🕒 ' . $T['sx']['bSteps'][3], ['', ''], '');
                } else {
                    foreach ($T['sx']['bStepsIn'] as $i => $s) {
                        $steps[] = $card(['🏢 ', '🪪 ', '🕒 '][$i] . $s, $i === 0 ? $road : ['', ''], $i === 0 ? $T['sx']['picRoad'] : '');
                    }
                }
            }
            $SP['border'] = ['dir' => $dir, 'steps' => $steps];
        }
    } catch (Throwable $e) {
        // pictures and steps are extras - the simple screen still works with text only
    }
    $SP['credit'] = $sat ? 'Satellite: Esri, Maxar, Earthstar Geographics' : '';
    /* #9: "this link works until ..." = the last travel date + track_link_days (WhereIs::linkExpired) */
    try {
        $days = Settings::getInt('track_link_days', 2);
        $last = (string) Database::scalar('SELECT MAX(travel_date) FROM booking_legs WHERE booking_id = :b', ['b' => (int) $booking['id']], '');
        if ($days > 0 && preg_match('/^\d{4}-\d{2}-\d{2}/', $last) === 1) {
            $SP['until'] = formatDate(addDaysISO(substr($last, 0, 10), min(365, $days)));
        }
    } catch (Throwable $e) {
    }
    /* #8: web push from this page (the same /api/push.php flow the app uses; pnr + the track key) */
    try {
        require_once INCLUDE_PATH . '/webpush.php';
        if (WebPush::enabled()) {
            $SP['push'] = ['on' => true, 'key' => WebPush::publicKey()];
            $SP['csrf'] = Security::csrfToken();
        }
    } catch (Throwable $e) {
    }
}
$langQs = $simpleForce !== '' ? '&amp;simple=' . $simpleForce : '';

http_response_code($authed ? 200 : ($paused ? 503 : 404));   // map0: 503 while keyed links are paused (map_track_links_on = 0)
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
?>
<!doctype html>
<html lang="<?= $e($lang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#12264E">
<title><?= $e($T['title']) ?> · <?= $e($company) ?></title>
<link rel="icon" href="/assets/img/favicon-32.png">
<script>/* The app's saved theme, before the first frame (8 Oct 2026): localStorage 'shg:theme' = light | dark | amoled, else the phone's setting. */
(function(){try{var d=document.documentElement,t=(localStorage.getItem('shg:theme')||'').replace(/"/g,'');if(t!=='light'&&t!=='dark'&&t!=='amoled')t=matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';d.setAttribute('data-theme',t==='light'?'light':'dark');if(t==='amoled')d.setAttribute('data-display','amoled');if(t!=='light'){var m=document.querySelector('meta[name="theme-color"]');if(m)m.setAttribute('content',t==='amoled'?'#000000':'#0E1626')}}catch(e){}})();
/* 26 Nov 2026 (fx1): the app's saved "reduced motion" (localStorage 'shg:motion' = reduced) stills the pulses here too. */
(function(){try{if((localStorage.getItem('shg:motion')||'').replace(/"/g,'')==='reduced')document.documentElement.setAttribute('data-motion','reduced')}catch(e){}})();
<?php if ($simpleOn): ?>/* journey1 (owner 30 Nov): Simple or Details before the first frame - ?simple=1|0 for this visit, else the saved
   choice (localStorage 'shg:trkSimple'), else ON for Nepali / Hindi on a touch phone. */
(function(){var d=document.documentElement,f=<?= json_encode($simpleForce) ?>,v='';try{v=localStorage.getItem('shg:trkSimple')||''}catch(e){}
if(f!=='')v=f;else if(v!=='1'&&v!=='0'){var t=false;try{t=matchMedia('(pointer:coarse)').matches}catch(e){}v=(<?= json_encode($lang !== 'en') ?>&&t)?'1':'0'}
d.setAttribute('data-simple',v);try{if(navigator.connection&&navigator.connection.saveData)d.setAttribute('data-save','1')}catch(e){}})();
<?php endif; ?></script>
<?= ThemeTokens::accentHead() ?>
<style>
/* 9 Oct 2026: the live screen - hero state, real progress, the whole run. Tokens follow the app (light / dark / AMOLED). */
:root{--pri:#1F4FA3;--orange:#F07C1F;--ink:#14213D;--muted:#56657F;--line:#E2E9F4;--bg:#F2F5FB;--card:#fff;--soft:#EAF0FB;--h1:#0F2550;--h2:#1F4FA3;--h3:#3D7BE0}
@media (prefers-color-scheme:dark){:root:not([data-theme="light"]){--pri:#8DB4FF;--ink:#EEF3FB;--muted:#A6B4CB;--line:#24324F;--bg:#0B1220;--card:#141E33;--soft:#1B2A47;--h1:#0B1A38;--h2:#173C82;--h3:#2559B8}}
:root[data-theme="dark"]{--pri:#8DB4FF;--ink:#EEF3FB;--muted:#A6B4CB;--line:#24324F;--bg:#0B1220;--card:#141E33;--soft:#1B2A47;--h1:#0B1A38;--h2:#173C82;--h3:#2559B8;color-scheme:dark}
:root[data-display="amoled"]{--bg:#000;--card:#0A0E15;--line:#1E2A3C;--soft:#121B2B;--h1:#000;--h2:#06122A;--h3:#0E2A5C}
/* 16 Nov 2026 (P5-4a): the app's weekly accent (includes/themetokens.php) on the page's own blue only.
   --pri is text / rings (dark = the light tint); --h2 / --h3 carry white text (dark = the solid accent).
   No data-accent (Fixed brand colour, a palette, ds.css unreadable) = the colours above, unchanged. */
:root[data-theme="light"][data-accent]{--pri:var(--royal);--h2:var(--royal);--h3:var(--royal)}
:root[data-theme="dark"][data-accent]{--pri:var(--royal)}
:root[data-theme="dark"][data-accent]:not([data-display="amoled"]){--h2:var(--accent-fill-strong);--h3:var(--accent-fill)}
/* The journey rail is status, not brand (16 Nov 2026 fix): its 'your stop' pill (.r em = --h2) and upcoming-stop rings
   (--pri) keep the page's own blue on every day, in every theme, so they never look like the orange 'Next' pill and
   next / passed rings (Saturday's burnt orange, Sunday's rose). Same values as the theme rows above; the accent above
   stays on the hero, the language tabs, the ETA tiles and the buttons. */
:root{--rail-ring:#1F4FA3;--rail-mine:#1F4FA3}
@media (prefers-color-scheme:dark){:root:not([data-theme="light"]){--rail-ring:#8DB4FF;--rail-mine:#173C82}}
:root[data-theme="dark"]{--rail-ring:#8DB4FF;--rail-mine:#173C82}
:root[data-display="amoled"]{--rail-mine:#06122A}
.rail{--pri:var(--rail-ring);--h2:var(--rail-mine)}
body{margin:0;background:var(--bg);color:var(--ink);font-family:system-ui,-apple-system,'Segoe UI',Roboto,'Noto Sans Devanagari',sans-serif}
.pulse{display:inline-block;width:10px;height:10px;border-radius:50%;background:#4ADE80;box-shadow:0 0 0 0 rgba(74,222,128,.6);margin-right:8px;vertical-align:middle}
@media (prefers-reduced-motion:no-preference){.pulse{animation:p 1.6s infinite}.r.nx i::after{animation:p2 1.8s infinite}.tick.go circle{animation:tk 15s linear forwards}.bar>i,.bar>b{transition:all .8s}}
@keyframes p{70%{box-shadow:0 0 0 12px rgba(74,222,128,0)}100%{box-shadow:0 0 0 0 rgba(74,222,128,0)}}
@keyframes p2{0%{box-shadow:0 0 0 0 rgba(240,124,31,.55)}70%{box-shadow:0 0 0 9px rgba(240,124,31,0)}100%{box-shadow:0 0 0 0 rgba(240,124,31,0)}}
@keyframes tk{to{stroke-dashoffset:0}}
:root[data-motion="reduced"] .pulse,:root[data-motion="reduced"] .r.nx i::after,:root[data-motion="reduced"] .tick.go circle{animation:none}
:root[data-motion="reduced"] .bar>i,:root[data-motion="reduced"] .bar>b{transition:none}
/* 10 Oct 2026 (HD pack): the small phone-with-map illustration beside the title (decorative;
   track-journey-s = a 128 px export for this 64 x 64 box). */
.h-row{display:flex;align-items:center;gap:12px}.h-row h1{flex:1;min-width:0}
.h-art{flex:none;width:64px;height:64px}.h-art img{display:block;width:100%;height:100%;object-fit:contain}
</style>
<link rel="stylesheet" href="/assets/css/track-live.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/track-live.css') ?>">
<?php if ($simpleOn): ?><link rel="stylesheet" href="/assets/css/track-simple.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/track-simple.css') ?>"><?php endif; ?>
</head>
<body>
<svg width="0" height="0" style="position:absolute" aria-hidden="true"><symbol id="fIN" viewBox="0 0 30 20"><rect width="30" height="20" fill="#fff"/><rect width="30" height="6.7" fill="#FF9933"/><rect y="13.3" width="30" height="6.7" fill="#138808"/><circle cx="15" cy="10" r="2.8" fill="none" stroke="#000080" stroke-width=".9"/><circle cx="15" cy="10" r=".7" fill="#000080"/></symbol><symbol id="fNP" viewBox="-1.2 -1.2 22.4 29.4"><path d="M0 0L20 12.5H6L20 27H0Z" fill="#DC143C" stroke="#003893" stroke-width="1.8" stroke-linejoin="round"/><path d="M2.3 7.2a3.7 3.7 0 0 0 7.4 0a3.7 2.6 0 0 1-7.4 0z" fill="#fff"/><circle cx="6" cy="8.7" r="1.3" fill="#fff"/><circle cx="6" cy="20" r="3" fill="#fff"/></symbol></svg>
<div class="wrap">
  <div class="top">
    <span class="brand"><picture><source srcset="/assets/img/logo-mark-96h-tm.webp" type="image/webp"><img src="/assets/img/logo-mark-96h-tm.png" width="65" height="34" alt=""></picture><span><?= $e($company) ?></span></span>
    <span aria-hidden="true"><svg class="fl"><use href="#fIN"/></svg><svg class="fl np"><use href="#fNP"/></svg></span>
    <div class="langs">
      <?php foreach (['ne' => 'ने', 'hi' => 'हि', 'en' => 'EN'] as $l => $lab): ?>
        <a class="<?= $l === $lang ? 'on' : '' ?>" href="?pnr=<?= $e(urlencode($pnr)) ?>&amp;k=<?= $e(urlencode($tok)) ?>&amp;lang=<?= $l ?><?= $langQs ?>"><?= $lab ?></a>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="h-row"><h1><?= $e($T['title']) ?></h1><span class="h-art" aria-hidden="true"><img src="/assets/img/hd/track-journey-s.webp?v=20261015e" width="128" height="128" alt="" loading="lazy" decoding="async"></span></div>
  <p class="sub"><?= $e($T['sub']) ?></p>

<?php if (!$authed): ?>
  <div class="card hero tone-bad"><div class="hrow"><div class="ic"><?= $paused ? '⏸️' : '🔒' ?></div><div><h2><?= $e($paused ? $T['paused'] : $T['notFound']) ?></h2></div></div></div>
  <a class="btn" href="tel:<?= $e(preg_replace('/[^0-9+]/', '', $phone)) ?>">📞 <?= $e($T['call']) ?> · <?= $e($phone) ?></a>
<?php else: ?>
<?php if ($simpleOn): $sx = $T['sx']; ?>
  <!-- journey1 (owner 30 Nov): "सजिलो यात्रा · Simple journey" - drawn by assets/js/track-simple.js from the same
       answer as the page (SHG_TRACK.D) + SHG_TRACK.P (pictures, border steps, share, push). Details = the page as before. -->
  <!-- ops1 (owner 30 Nov): what the bus crew / office announced (drawn by track-simple.js drawAnn from D.announcements,
       every text set with textContent / escaped). Outside #simple so the Details view shows it too. -->
  <section class="card sx-halt sx-ann hidden" id="sxAnn" aria-live="polite"></section><!-- ops1 review: polite - the NEW one is said once by the banner (role=alert) -->
  <style>.sx-ann{border:2px solid #F59E0B;margin:0 0 12px}.sx-ann .sx-hic{background:#FEF3C7}.sx-ann>div{min-width:0}.sx-ann b,.sx-ann span{overflow-wrap:anywhere}
  .sx-ann ul{list-style:none;margin:8px 0 0;padding:8px 0 0;border-top:1px dashed var(--line)}.sx-ann li{font-size:14px;color:var(--muted);margin:2px 0;overflow-wrap:anywhere}
  :root[data-theme="dark"] .sx-ann .sx-hic{background:rgba(245,158,11,.22)}</style>
  <div class="sx-mode" role="group" aria-label="<?= $e($sx['modeH']) ?>">
    <button type="button" id="sxOn" data-v="1">👵 <?= $e($sx['simple']) ?><?= $lang !== 'en' ? ' · Simple' : '' ?></button>
    <button type="button" id="sxOff" data-v="0">📋 <?= $e($sx['details']) ?></button>
  </div>
  <section id="simple" class="sx" aria-label="<?= $e($sx['modeH']) ?>">
    <div class="sx-status tone-<?= $e($head['tone']) ?>" id="sxStatus" aria-live="polite">
      <small id="sxNowL"><?= $e($sx['now']) ?></small>
      <h2 id="sxTitle"><?= $e($head['title']) ?></h2>
      <p id="sxSub"><?= $e($head['sub']) ?></p>
      <div class="sx-chips" id="sxChips"></div>
    </div>
    <div class="sx-scene" id="sxScene" aria-hidden="true">
      <div class="sx-sky"><i class="sx-sun"></i><i class="sx-hill h1"></i><i class="sx-hill h2"></i></div>
      <div class="sx-road"><i class="sx-lane"></i><i class="sx-done" id="sxDone"></i></div>
      <span class="sx-end a"><svg class="fl"><use href="#fIN"/></svg> <?= $e($routeEnds[0] ?? '') ?></span>
      <span class="sx-end b"><?= $e($routeEnds[1] ?? '') ?> <svg class="fl np"><use href="#fNP"/></svg></span>
      <div class="sx-bus" id="sxBus"><img src="<?= $e($SP['bus']) ?>" width="480" height="240" alt="" decoding="async"><b>🚌</b></div>
    </div>
    <p class="sx-tag" id="sxTag"></p>
    <p class="sx-saved hidden" id="sxSaved"></p>
    <div class="sx-btns">
      <button type="button" id="sxSpeak"><span aria-hidden="true">🔊</span><?= $e($sx['speak']) ?></button>
      <a id="sxFamily" href="<?= $e($shareUrl) ?>" target="_blank" rel="noopener"><span aria-hidden="true">💬</span><?= $e($sx['family']) ?></a>
      <a id="sxOffice" href="tel:<?= $e($SP['tel']) ?>"><span aria-hidden="true">📞</span><?= $e($sx['office']) ?></a>
    </div>
    <button type="button" class="sx-alert" id="sxAlerts">🔔 <?= $e($sx['alertsOn']) ?></button>
    <p class="sx-amsg hidden" id="sxAlertMsg" role="status"></p>
    <section class="card sx-halt hidden" id="sxHalt" aria-live="polite"></section>
    <section class="card sx-list">
      <h3><?= $e($sx['route']) ?></h3>
      <ol class="sx-rail" id="sxRail"></ol>
      <p class="note">🕒 <?= $e($T['istNote']) ?></p>
      <?php if ($SP['credit'] !== ''): ?><p class="note sx-credit"><?= $e($SP['credit']) ?></p><?php endif; ?>
    </section>
<?php if (!empty($SP['border']['steps'])): ?>
    <section class="card sx-border" id="sxBorder">
      <h3>🛂 <?= $e($sx['borderH']) ?> <svg class="fl"><use href="#fIN"/></svg><svg class="fl np"><use href="#fNP"/></svg></h3>
      <p class="sx-bstat hidden" id="sxBStat"></p>
      <ol class="sx-steps">
<?php foreach ($SP['border']['steps'] as $i => $st): ?>
        <li><b class="sx-n"><?= $lang === 'ne' ? strtr((string) ($i + 1), ['०', '१', '२', '३', '४', '५', '६', '७', '८', '९']) : $i + 1 ?></b><div><p><?= $e($st['t']) ?></p><?php if (!empty($st['pic'])): ?>
          <figure><img src="<?= $e($st['pic']) ?>" alt="<?= $e($st['cap']) ?>" loading="lazy" decoding="async" width="320" height="200"><figcaption><?= $e($st['cap']) ?><?= $st['kind'] === 'satellite' ? ' · ' . $e($sx['sat']) : '' ?></figcaption></figure><?php endif; ?></div></li>
<?php endforeach; ?>
      </ol>
    </section>
<?php endif; ?>
  </section>
  <div class="sx-banner hidden" id="sxBanner" role="alert"><p id="sxBannerT"></p><button type="button" id="sxBannerX"><?= $e($sx['ok']) ?></button></div>
<?php endif; ?>
  <div class="det">
  <section class="card hero tone-<?= $e($head['tone']) ?>" id="headCard" data-lang="<?= $e($lang) ?>" aria-live="polite">
    <span class="clk" id="clk"></span>
    <div class="hrow"><div class="ic" id="hIcon"><?= $head['icon'] ?></div>
      <div><h2 id="hTitle"><?= !empty($status['live']) ? '<i class="pulse"></i>' : '' ?><?= $e($head['title']) ?></h2><p id="hSub"><?= $e($head['sub']) ?></p></div></div>
    <div class="chips" id="chips"></div>
    <div class="big hidden" id="big"><small id="bigL"></small><b id="bigV"></b><span id="bigS"></span></div>
  </section>

  <section class="card">
    <div class="pl"><span id="pKm"></span><span id="pTag"></span></div>
    <div class="bar" id="bar" aria-hidden="true"><i id="fill" style="width:0"></i><b id="busDot" class="hidden">🚌</b></div>
    <div class="ends"><span><?= $e($routeEnds[0] ?? '') ?></span><span><?= $e($routeEnds[1] ?? '') ?></span></div>
    <div class="tiles"><div><small><?= $e($T['toStop']) ?></small><b id="tS">—</b><em id="tSe"></em></div><div><small id="tDl"><?= $e(sprintf($T['toDest'], (string) ($routeEnds[1] ?? ''))) ?></small><b id="tD">—</b><em id="tDe"></em></div></div>
    <p class="note hidden" id="ttNote"><?= $e($T['ttNote']) ?></p>
  </section>

  <!-- 20 Nov 2026: timetable vs live - two lanes, drawn by track-live.js from status().pace -->
  <section class="card pace hidden" id="pace" aria-live="polite"></section>

<?php if ($mapV !== null): ?>
  <section class="card" id="mapCard">
    <button type="button" class="btn blue" id="mapBtn">🗺️ <?= $e($T['showMap']) ?></button>
    <p class="note" id="mapSub"><?= $e($T['mapSub']) ?></p>
  </section>
<?php endif; ?>

  <section class="card">
    <div class="grid">
      <div><small><?= $e($T['route']) ?></small><b><?= $e((string) ($status['route'] ?? '')) ?></b></div>
      <div><small><?= $e($T['date']) ?></small><b><?= $e(formatDate((string) ($status['date'] ?? ''))) ?></b></div>
      <div><small><?= $e($T['stop']) ?></small><b><?= $e((string) ($status['stop'] ?? '')) ?><?= ($status['stopTime'] ?? '') !== '' ? ' · ' . $e(substr((string) $status['stopTime'], 0, 5)) : '' ?></b></div>
<?php if ($authed && $going['n'] > 0): /* st1: how many of this ticket travel, and on which berths; no name on a forwarded page */ ?>
      <div><small><?= $e(['en' => 'Travelling', 'hi' => 'यात्री'][$lang] ?? 'जाने यात्रु') ?></small><b><?= $e($going['n'] . ' ' . (['en' => $going['n'] === 1 ? 'person' : 'people', 'hi' => 'लोग'][$lang] ?? 'जना') . ($going['seats'] !== '' ? ' · ' . $going['seats'] : '')) ?></b></div>
<?php endif; ?>
      <div><small><?= $e($T['pnr']) ?></small><b><?= $e($pnr) ?><?= ($status['bus'] ?? '') !== '' ? ' · ' . $e((string) $status['bus']) : '' ?></b></div>
    </div>
  </section>

  <section class="card<?= $stopCnt + $haltCnt === 0 ? ' hidden' : '' ?>" id="jr">
    <h3><?= $e($T['journey']) ?> <span id="jrCnt"><?= $e(sprintf($T['places'], $stopCnt, $haltCnt)) ?><?= !empty($status['displayKm']) ? ' · ' . number_format((int) $status['displayKm']) . ' km' : '' ?></span></h3>
    <ol class="rail" id="rail"></ol>
    <?php if ($haltCnt > 0): ?><p class="note"><?= $e($T['approxNote']) ?></p><?php endif; ?>
    <p class="note"><svg class="fl"><use href="#fIN"/></svg> Rupaidiha — <?= $e($T['border']) ?> · <svg class="fl np"><use href="#fNP"/></svg> <?= $e($T['across']) ?></p>
    <p class="note">🕒 <?= $e($T['istNote']) ?></p>
  </section>

  <div class="btns">
    <a class="btn wa" href="<?= $e($shareUrl) ?>" target="_blank" rel="noopener">💬 <?= $e($T['share']) ?></a>
    <?php $lkMap = empty($status['live']) && !empty($status['lastKnown']); ?>
    <a class="btn blue <?= empty($status['live']) && !$lkMap ? 'hidden' : '' ?>" id="mapsBtn" href="<?= !empty($status['live']) ? 'https://maps.google.com/?q=' . $e((string) $status['lat']) . ',' . $e((string) $status['lng']) : ($lkMap ? 'https://maps.google.com/?q=' . $e((string) $status['lastLat']) . ',' . $e((string) $status['lastLng']) : '#') ?>" target="_blank" rel="noopener">🗺️ <span id="mapsTxt"><?= $e($lkMap ? $T['mapsLast'] : $T['maps']) ?></span></a>
    <a class="btn" href="tel:<?= $e(preg_replace('/[^0-9+]/', '', $phone)) ?>">📞 <?= $e($T['call']) ?> · <?= $e($phone) ?></a>
  </div>
  </div><!-- /.det -->
  <p class="meta"><svg class="tick" id="tk" viewBox="0 0 14 14" aria-hidden="true"><circle cx="7" cy="7" r="6"/></svg><span id="meta"><?= $e($meta) ?></span></p>

<script>
(function(){
  var T = <?= json_encode(array_diff_key($T, array_flip(['title', 'sub', 'notFound', 'paused', 'stop', 'date', 'bus', 'pnr', 'route', 'share', 'shareText', 'call', 'toStop', 'journey', 'approxNote', 'ttNote', 'across', 'showMap', 'mapSub', 'istNote'])), JSON_UNESCAPED_UNICODE) ?>;
  var url = '/api/whereis.php?pnr=<?= $e(rawurlencode($pnr)) ?>&k=<?= $e(rawurlencode($tok)) ?>';
  var $ = function(id){ return document.getElementById(id); };
  /* Positional tokens, like the server's sprintf: %1$d / %2$s / %3$d (and a bare %s / %d). */
  function fill(s, a){ return String(s).replace(/%(\d)\$[ds]/g, function(m, n){ var v = a[+n - 1]; return v === undefined || v === null ? '' : String(v); }).replace(/%[ds]/, function(){ var v = a[0]; return v == null ? '' : String(v); }); }
  /* minutes as the server's headline prints them: 45 min / 2 h / 2 h 15 min */
  function dur(m){ m = +m; return m < 60 ? fill(T.mins, [m]) : (m % 60 ? fill(T.hm, [Math.floor(m / 60), m % 60]) : fill(T.hrs, [m / 60])); }
  /* The rest of the live screen (chips, bar, tiles, rail, clock) is assets/js/track-live.js. */
  var S = window.SHG_TRACK = {T: T, fill: fill, D: <?= json_encode($slim, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>};
<?php if ($simpleOn): ?>  /* journey1 (owner 30 Nov): the Simple journey screen's first-paint extras (pictures, border, share, push) + the stale limit */
  S.P = <?= json_encode($SP, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'null' ?>; S.stale = <?= (int) $staleSec ?>; S.okAt = Date.now();
<?php endif; ?>
  function paint(d){
    S.D = d;
    var card = $('headCard'), icon = '🚌', title = T.notLive, sub = T.notLiveSub, tone = 'muted', live = !!d.live;
    var gone = !!d.pickupPassed && (d.state === 'departed' || d.state === 'on_route' || d.tripStatus === 'departed');
    if (d.bookingStatus !== 'confirmed') { icon = '⏳'; title = T.ticketOnly; sub = ''; }
    else if (d.state === 'cancelled') { icon = '❌'; title = T.cancelled; sub = ''; tone = 'bad'; }
    else if (d.state === 'arrived' || d.state === 'completed') { icon = '🏁'; title = T.arrived; sub = ''; tone = 'ok'; }
    else if (live && d.onBoard) { title = fill(T.onWay, [d.drop]); tone = 'ok';
      var dk = d.dropKm >= 100 ? Math.round(d.dropKm) : d.dropKm;
      sub = d.dropEtaMin != null ? fill(T.onWayEta, [dur(d.dropEtaMin), dk]) : (d.dropKm != null ? fill(T.onWayKm, [dk]) : ''); }
    else if (live && d.passed) { icon = '⚠️'; title = T.passed; sub = ''; tone = 'warn'; }
    else if (live && d.notLeft && T.sx && T.sx.notLeft) { icon = '🅿️'; title = T.sx.notLeft; tone = 'muted';   // map3: at its start before departure
      sub = d.pickupTs && T.sx.comesAt ? fill(T.sx.comesAt, [hhmm((+d.pickupTs + (+d.delayMin || 0) * 60) * 1000), d.stop || '']) : ''; }
    else if (live) { icon = '📍'; title = T.live; tone = 'ok';
      sub = d.etaMin !== null ? (fill(T.eta, [d.etaMin, d.stop]) + ' · ' + T.km.replace('%s', d.km)) : ''; }
    else if (d.lastKnown) { icon = '⏸'; title = d.lastStop ? fill(T.lastKnown, [d.lastAt, d.lastStop, d.lastAgeMin]) : fill(T.lastSeen, [d.lastAt, d.lastAgeMin]); sub = gone ? T.gone : ''; }
    else if (d.delayMin > 0) { icon = '⏰'; title = T.delay.replace('%d', d.delayMin); sub = d.delayNote || ''; tone = 'warn'; }
    else if (gone) { title = T.gone; sub = ''; }
    else if (d.runningSinceMin != null && d.state !== 'cancelled') { title = T.ttTitle; sub = T.leftSub; }
    card.className = 'card hero tone-' + tone;
    $('hIcon').textContent = icon;
    $('hTitle').innerHTML = (live ? '<i class="pulse"></i>' : '') + title.replace(/[<>&]/g, function(c){ return {'<':'&lt;','>':'&gt;','&':'&amp;'}[c]; });
    $('hSub').textContent = sub;
    var maps = $('mapsBtn');
    if (live && d.lat) { maps.classList.remove('hidden'); maps.href = 'https://maps.google.com/?q=' + d.lat + ',' + d.lng; $('mapsTxt').textContent = T.maps; }
    else if (!live && d.lastKnown && d.lastLat) { maps.classList.remove('hidden'); maps.href = 'https://maps.google.com/?q=' + d.lastLat + ',' + d.lastLng; $('mapsTxt').textContent = T.mapsLast; }
    else { maps.classList.add('hidden'); }
    $('meta').textContent = live && d.fixAge !== null ? T.updated.replace('%s', d.fixAge < 60 ? d.fixAge + ' s' : Math.round(d.fixAge / 60) + ' min') : T.refresh;
    if (S.extra) S.extra(d);
    if (S.mapUpdate) S.mapUpdate(d);   // the road map, once opened (assets/js/track-map.js)
  }
  /* the small ring beside "refreshes every 15 s" fills up to the next refresh */
  function spin(){ var k = $('tk'); k.classList.remove('go'); void k.getBoundingClientRect(); k.classList.add('go'); }
  /* 26 Nov 2026 (fx1): never an old position shown as live. `real` = the last answer the server gave,
     `okAt` = when it came. When this phone gets no fresh answer for STALE seconds (its own network is
     gone, a request hangs, the server is not answering) the page is repainted from an honest copy of
     that answer: not live, "last seen HH:MM", no ETA, no GPS tags, the coach grey on the map. The next
     good answer puts everything back. STALE = track_stale_sec, 0 = off (the page keeps the last answer). */
  var STALE = <?= (int) $staleSec ?>, real = S.D, okAt = Date.now(), busy = false, reqAt = 0, agedKey = -1;
  function hhmm(ms){ try { return new Date(ms).toLocaleTimeString('en-GB', {timeZone: 'Asia/Kolkata', hour: '2-digit', minute: '2-digit'}); } catch (e) { return ''; } }
  function copy(a){ var o = {}, k; for (k in a) if (Object.prototype.hasOwnProperty.call(a, k)) o[k] = a[k]; return o; }
  function aged(now){
    var o = copy(real);
    if (real.live) {
      var at = okAt - (real.fixAge || 0) * 1000;   // when the coach was really there
      o.live = false; o.lastKnown = true; o.lastLat = real.lat; o.lastLng = real.lng; o.lastAt = hhmm(at);
      o.aged = true;   // map2: the road map's push never turns this offline copy live again
      o.lastAgeMin = Math.max(1, Math.round((now - at) / 60000));
      o.lastStop = (real.pace && real.pace.liveName) || '';
      o.lat = o.lng = o.etaMin = o.dropEtaMin = o.kmh = o.fixAge = o.destEta = null;
      o.progress = {km: null, pct: null, source: 'none'};
      if (real.pace) { o.pace = copy(real.pace); o.pace.livePct = o.pace.lateMin = o.pace.liveName = o.pace.liveKm = null; }
      o.timeline = (real.timeline || []).map(function(r){ var c = copy(r); delete c.eta; return c; });
      /* journey1 review: the Simple screen's GPS extras age with the fix - no "stopped here", no GPS
         halt / border ETA, no "at the border now" from an answer this phone can no longer refresh. */
      o.atHalt = null;
      if (real.nextHalt) { o.nextHalt = copy(real.nextHalt); o.nextHalt.eta = null; o.nextHalt.approx = true; }
      if (real.nextBorder) { o.nextBorder = copy(real.nextBorder); o.nextBorder.eta = null; o.nextBorder.at = false; }
      if (o.why && o.why.type === 'seen') o.why = null;   // map3: "at a halt / at the border now (GPS)" is not true of an old copy
      o.notLeft = false;
    } else if (real.lastKnown && real.lastAgeMin != null) {
      o.lastAgeMin = real.lastAgeMin + Math.floor((now - okAt) / 60000);
    }
    return o;
  }
  function age(){
    if (!STALE || !real || document.hidden) return;
    var now = Date.now(), gap = now - okAt;
    if (busy && now - reqAt < 3000) return;   // an answer is on its way: no flash of "not live" on coming back to the page
    if (gap <= STALE * 1000) {
      if (real.live && real.fixAge != null) { var fa = real.fixAge + Math.round(gap / 1000); $('meta').textContent = T.updated.replace('%s', fa < 60 ? fa + ' s' : Math.round(fa / 60) + ' min'); }
      return;
    }
    var key = Math.floor(gap / 60000);
    if (key !== agedKey) { agedKey = key; paint(aged(now)); }
    $('meta').textContent = fill(T.offline, [hhmm(okAt)]);
  }
  /* The link ran out (2 days after the trip) or the ticket is gone while the page stayed open: load the
     page once more, the server then shows its "link not valid" card. Once a minute at most. */
  function expired(){
    try { var t = +sessionStorage.getItem('shgTrk404') || 0; if (Date.now() - t < 60000) return; sessionStorage.setItem('shgTrk404', String(Date.now())); } catch (e) { return; }
    location.reload();
  }
  function tick(){
    if (document.hidden || busy) return;   // one request at a time: a slow one is not piled on
    busy = true; reqAt = Date.now();
    var ctl = window.AbortController ? new AbortController() : null;
    var tm = setTimeout(function(){ if (ctl) ctl.abort(); else busy = false; }, 12000);   // a hung request on a weak network
    fetch(url, {cache: 'no-store', signal: ctl ? ctl.signal : undefined}).then(function(r){
      return r.ok || r.status === 404 ? r.json().then(function(j){ return {s: r.status, j: j}; }) : null;
    }).then(function(x){
      var j = x && x.j;
      if (j && j.ok && j.data) { real = j.data; okAt = S.okAt = Date.now(); agedKey = -1; paint(real); }
      else if (x && x.s === 404 && j && j.ok === false) expired();   // our own "not found", not a proxy's error page
      spin();
    }).catch(function(){}).then(function(){ clearTimeout(tm); busy = false; age(); });
  }
  /* 20 Oct 2026: the road map (assets/js/track-map.js + MapLibre) loads only on this tap - 3G phones pay nothing until then. */
  var mb = $('mapBtn');
  if (mb) mb.onclick = function(){
    mb.disabled = true; mb.textContent = T.mapLoading;
    S.mapCfg = {url: '/api/track-map.php?pnr=<?= $e(rawurlencode($pnr)) ?>&k=<?= $e(rawurlencode($tok)) ?>', css: '/assets/css/track-map.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/track-map.css') ?>',
      ownStyle: '/assets/nav/own-style.js?v=<?= (int) @filemtime(__DIR__ . '/assets/nav/own-style.js') ?>',
      /* Map Wave 2: "me -> my pickup" (POST, never in a URL) */
      walk: '/api/track-walk.php', pnr: <?= json_encode($pnr, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, k: <?= json_encode($tok, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
      /* map2: the push channel (sent in a frame after the socket opens - never in the URL) */
      trk: <?= json_encode($trkCh) ?>, stale: <?= (int) $staleSec ?>};
    var s = document.createElement('script'); s.src = '/assets/js/track-map.js?v=<?= (int) @filemtime(__DIR__ . '/assets/js/track-map.js') ?>';
    s.onerror = function(){ mb.disabled = false; mb.textContent = T.mapFail; };
    document.head.appendChild(s);
  };
  spin();
  setInterval(tick, 15000);
  setInterval(age, 5000);
  document.addEventListener('visibilitychange', function(){ if (!document.hidden) { tick(); age(); } });
  window.addEventListener('online', tick);
})();
</script>
<script defer src="/assets/js/track-live.js?v=<?= (int) @filemtime(__DIR__ . '/assets/js/track-live.js') ?>"></script>
<?php if ($simpleOn): ?><script defer src="/assets/js/voice-pick.js?v=<?= (int) @filemtime(__DIR__ . '/assets/js/voice-pick.js') ?>"></script><?php /* voice1: female voice */ ?><script defer src="/assets/js/track-simple.js?v=<?= (int) @filemtime(__DIR__ . '/assets/js/track-simple.js') ?>"></script><?php endif; ?>
<?php /* wc1 VR9: "बोल्ने सहायक" reads this ticket's reminders aloud (switch voice_remind_customer_on; opt-in per phone) */ require_once INCLUDE_PATH . '/voicefeed.php'; if (VoiceFeed::customerOn()): ?><script defer src="/assets/js/38-voice.js?v=<?= (int) @filemtime(__DIR__ . '/assets/js/38-voice.js') ?>" data-cfg="<?= $e((string) json_encode(VoiceFeed::config() + ['on' => 1, 'cust' => 1])) ?>"></script><script defer src="/assets/js/39-voice-remind.js?v=<?= (int) @filemtime(__DIR__ . '/assets/js/39-voice-remind.js') ?>" data-pnr="<?= $e($pnr) ?>" data-k="<?= $e($tok) ?>" data-lang="<?= $e($lang) ?>"></script><?php endif; ?>
<?php endif; ?>
</div>
</body>
</html>
