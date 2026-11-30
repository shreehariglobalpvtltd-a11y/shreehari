/* =====================================================================
   me.js — the member's own portal: ID card, visiting card, wallet,
   documents, profile, fingerprint sign-in. Phone first.
   ===================================================================== */
(function () {
  'use strict';
  var C = window.APME || {};
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); };
  var money = function (n) { n = +n || 0; var s = Math.abs(n).toLocaleString('en-IN', { maximumFractionDigits: 2, minimumFractionDigits: Math.abs(n) % 1 ? 2 : 0 }); return '₹' + s; };

  var W = {
    en: { hi: 'Hello', signIn: 'Sign in', signLead: 'Your registered mobile — a code comes on WhatsApp. Agent code optional.', code: 'Agent code (optional)', mobile: 'Registered mobile',
      pickQ: 'Which ID?', pickLead: 'This WhatsApp number has more than one ID. Choose the one to open.',
      sendCode: 'Send code on WhatsApp', otp: 'Code from WhatsApp', verify: 'Sign in', fp: 'Sign in with fingerprint / face', staff: 'Office staff sign in', apply: 'Not an agent yet? Apply',
      t_id: 'ID', t_card: 'Card', t_wallet: 'Wallet', t_docs: 'Docs', t_me: 'Profile',
      tapFlip: 'Tap the card to see the back', download: 'Download', print: 'Print', share: 'Share', verifyLink: 'Verify link', copy: 'Copy link', copied: 'Copied',
      allCards: 'All cards (PDF)', allDocs: 'All my documents', docKind: 'What is it?', pickFile: 'Upload from phone', camera: 'Camera', docAddLead: 'Pick a photo or PDF from the phone, or take one with the camera — it is added to your form and the office sees it.', myForm: 'मेरो फारम · My form (PDF)', myFormLead: 'The application form you filled — A4, 2 pages, with your photo and code.',
      valid: 'Valid', suspended: 'Suspended', expired: 'Expired', revoked: 'Revoked', inactive: 'Not active', validTill: 'Valid till {d}',
      vcLead: 'Scanning the QR opens a WhatsApp chat with this number.', waOnCard: 'WhatsApp number printed on the card', otherPhone: 'Second phone (optional)', tagline: 'Line under the company name',
      greeting: 'Message ready when someone scans', greetingHint: 'Keep it short (about 3 words) — a long message is left off the printed QR so it still scans.', theme: 'Style', royal: 'Royal', gold: 'Gold', night: 'Night', wave: 'Wave', minimal: 'Minimal', save: 'Save', saved: 'Saved — your cards are updated', shareWa: 'Share on WhatsApp',
      available: 'Commission you can withdraw', holding: 'Company cash with you', month: 'Earned this month', withdraw: 'Withdraw', payIn: 'Pay company', statement: 'Statement', payout: 'Payout',
      passbook: 'Passbook', requests: 'Requests', none: 'Nothing yet', amount: 'Amount', all: 'All', note: 'Note (optional)', send: 'Send request', withdrawLead: 'The office pays it to', notSet: 'add payout details in Profile',
      payLead: 'Pay with any UPI app, then send the reference (UTR).', payUpi: 'Pay with UPI app', utr: 'UTR / reference', proof: 'Screenshot (optional)', purpose: 'What is it for?', handover: 'Cash I collected', security: 'Security deposit',
      method: 'Paid by', sentOffice: 'Sent — the office will confirm', from: 'From', to: 'To', getPdf: 'Get PDF',
      commission: 'Commission', commission_void: 'Commission reversed', payout_e: 'Paid to you', cash_due: 'Cash collected', cash_handover: 'Cash handed over', adjustment: 'Adjustment',
      docs: 'My documents', kyc: 'KYC', docFront: 'ID (front)', docBack: 'ID (back) / address proof', replace: 'Replace', addFile: 'Add', open: 'Open',
      photo: 'Photo', photoLead: 'Your ID card uses this photo.', changePhoto: 'Change photo', camera: 'Camera', details: 'Details', blood: 'Blood group', emergency: 'Emergency contact', emName: 'Name', emPhone: 'Phone',
      dob: 'Date of birth', bank: 'Payout details', upi: 'UPI ID', holder: 'Account holder', account: 'Account number', ifsc: 'IFSC', esewa: 'eSewa', khalti: 'Khalti',
      security_t: 'Sign-in & security', fpOn: 'Turn on fingerprint / face sign-in', fpLead: 'Next time, sign in with your finger — no OTP.', fpAdded: 'Fingerprint sign-in is on', remove: 'Remove',
      waLinked: 'WhatsApp numbers linked to your code', waHow: 'On another WhatsApp, send: LINK', signOut: 'Sign out', lang: 'Language', office: 'Office', adminPanel: 'Admin panel',
      open_s: 'Waiting', paid_s: 'Paid', declined_s: 'Declined', confirmed_s: 'Confirmed', net: 'No connection — try again.', loading: 'Loading…' },
    ne: { hi: 'नमस्ते', signIn: 'लगइन', signLead: 'दर्ता भएको मोबाइल — WhatsApp मा कोड आउँछ। एजेन्ट कोड ऐच्छिक।', code: 'एजेन्ट कोड (ऐच्छिक)', mobile: 'दर्ता भएको मोबाइल',
      pickQ: 'कुन ID?', pickLead: 'यो WhatsApp नम्बरमा एकभन्दा बढी ID छन्। खोल्ने ID छान्नुहोस्।',
      sendCode: 'WhatsApp मा कोड पठाउनुहोस्', otp: 'WhatsApp मा आएको कोड', verify: 'लगइन गर्नुहोस्', fp: 'औंठा / अनुहारले लगइन', staff: 'अफिस स्टाफ लगइन', apply: 'एजेन्ट बन्न आवेदन',
      t_id: 'ID', t_card: 'कार्ड', t_wallet: 'वालेट', t_docs: 'कागजात', t_me: 'प्रोफाइल',
      tapFlip: 'पछाडि हेर्न कार्डमा थिच्नुहोस्', download: 'डाउनलोड', print: 'प्रिन्ट', share: 'सेयर', verifyLink: 'प्रमाणित लिंक', copy: 'लिंक कपी', copied: 'कपी भयो',
      allCards: 'सबै कार्ड (PDF)', allDocs: 'मेरा सबै कागजात', docKind: 'कुन कागजात?', pickFile: 'फोनबाट अपलोड', camera: 'क्यामेरा', docAddLead: 'फोनको फोटो वा PDF छान्नुहोस्, वा क्यामेराले खिच्नुहोस् — तपाईंको फारममा जोडिन्छ र अफिसले देख्छ।', myForm: 'मेरो फारम · My form (PDF)', myFormLead: 'तपाईंले भरेको आवेदन फारम — A4, २ पाना, फोटो र कोडसहित।',
      valid: 'मान्य', suspended: 'रोकिएको', expired: 'म्याद सकियो', revoked: 'रद्द', inactive: 'सक्रिय छैन', validTill: '{d} सम्म मान्य',
      vcLead: 'QR स्क्यान गर्दा यही नम्बरमा सिधै WhatsApp खुल्छ।', waOnCard: 'कार्डमा छापिने WhatsApp नम्बर', otherPhone: 'अर्को फोन (ऐच्छिक)', tagline: 'कम्पनीको नामतलको लाइन',
      greeting: 'स्क्यान गर्दा तयार हुने सन्देश', greetingHint: 'छोटो राख्नुहोस् (३ शब्द जति) — लामो सन्देश छापिएको QR मा राखिँदैन, ताकि QR सजिलै स्क्यान होस्।', theme: 'शैली', royal: 'शाही', gold: 'सुनौलो', night: 'रात', wave: 'लहर', minimal: 'सादा', save: 'सेभ', saved: 'सेभ भयो — कार्ड अपडेट भयो', shareWa: 'WhatsApp मा सेयर',
      available: 'निकाल्न मिल्ने कमिसन', holding: 'तपाईंसँग कम्पनीको नगद', month: 'यो महिनाको कमाइ', withdraw: 'निकाल्ने', payIn: 'कम्पनीलाई तिर्ने', statement: 'स्टेटमेन्ट', payout: 'भुक्तानी',
      passbook: 'पासबुक', requests: 'अनुरोधहरू', none: 'अहिलेसम्म केही छैन', amount: 'रकम', all: 'सबै', note: 'टिप्पणी (ऐच्छिक)', send: 'अनुरोध पठाउनुहोस्', withdrawLead: 'अफिसले यहाँ पठाउँछ:', notSet: 'प्रोफाइलमा भुक्तानी विवरण थप्नुहोस्',
      payLead: 'कुनै पनि UPI एपले तिर्नुहोस्, अनि UTR पठाउनुहोस्।', payUpi: 'UPI एपले तिर्नुहोस्', utr: 'UTR / सन्दर्भ नम्बर', proof: 'स्क्रिनसट (ऐच्छिक)', purpose: 'केको लागि?', handover: 'मैले उठाएको नगद', security: 'धरौटी',
      method: 'माध्यम', sentOffice: 'पठाइयो — अफिसले पुष्टि गर्छ', from: 'देखि', to: 'सम्म', getPdf: 'PDF लिनुहोस्',
      commission: 'कमिसन', commission_void: 'कमिसन फिर्ता', payout_e: 'तपाईंलाई भुक्तानी', cash_due: 'नगद उठाइयो', cash_handover: 'नगद बुझाइयो', adjustment: 'मिलान',
      docs: 'मेरा कागजात', kyc: 'KYC', docFront: 'परिचयपत्र (अगाडि)', docBack: 'परिचयपत्र (पछाडि) / ठेगाना प्रमाण', replace: 'बदल्नुहोस्', addFile: 'थप्नुहोस्', open: 'खोल्नुहोस्',
      photo: 'फोटो', photoLead: 'तपाईंको ID कार्डमा यही फोटो।', changePhoto: 'फोटो बदल्नुहोस्', camera: 'क्यामेरा', details: 'विवरण', blood: 'रगत समूह', emergency: 'आपतकालीन सम्पर्क', emName: 'नाम', emPhone: 'फोन',
      dob: 'जन्म मिति', bank: 'भुक्तानी विवरण', upi: 'UPI ID', holder: 'खातावाला', account: 'खाता नम्बर', ifsc: 'IFSC', esewa: 'eSewa', khalti: 'Khalti',
      security_t: 'लगइन र सुरक्षा', fpOn: 'औंठा / अनुहार लगइन खोल्नुहोस्', fpLead: 'अर्को पटक OTP बिना औंठाले लगइन।', fpAdded: 'औंठा लगइन खुल्यो', remove: 'हटाउनुहोस्',
      waLinked: 'तपाईंको कोडसँग जोडिएका WhatsApp', waHow: 'अर्को WhatsApp बाट पठाउनुहोस्: LINK', signOut: 'लगआउट', lang: 'भाषा', office: 'अफिस', adminPanel: 'एडमिन प्यानल',
      open_s: 'पर्खँदै', paid_s: 'भुक्तानी भयो', declined_s: 'अस्वीकृत', confirmed_s: 'पुष्टि भयो', net: 'इन्टरनेट छैन — फेरि प्रयास गर्नुहोस्।', loading: 'खुल्दैछ…' },
    hi: { hi: 'नमस्ते', signIn: 'लॉगिन', signLead: 'रजिस्टर्ड मोबाइल — WhatsApp पर कोड आएगा। एजेंट कोड वैकल्पिक।', code: 'एजेंट कोड (वैकल्पिक)', mobile: 'रजिस्टर्ड मोबाइल',
      pickQ: 'कौन सी ID?', pickLead: 'इस WhatsApp नंबर पर एक से ज़्यादा ID हैं। खोलने वाली ID चुनें।',
      sendCode: 'WhatsApp पर कोड भेजें', otp: 'WhatsApp पर आया कोड', verify: 'लॉगिन करें', fp: 'अंगूठे / चेहरे से लॉगिन', staff: 'ऑफिस स्टाफ लॉगिन', apply: 'एजेंट बनने के लिए आवेदन',
      t_id: 'ID', t_card: 'कार्ड', t_wallet: 'वॉलेट', t_docs: 'दस्तावेज़', t_me: 'प्रोफ़ाइल',
      tapFlip: 'पीछे देखने के लिए कार्ड दबाएँ', download: 'डाउनलोड', print: 'प्रिंट', share: 'शेयर', verifyLink: 'सत्यापन लिंक', copy: 'लिंक कॉपी', copied: 'कॉपी हुआ',
      allCards: 'सभी कार्ड (PDF)', allDocs: 'मेरे सभी दस्तावेज़', docKind: 'कौन सा दस्तावेज़?', pickFile: 'फ़ोन से अपलोड', camera: 'कैमरा', docAddLead: 'फ़ोन से फ़ोटो या PDF चुनें, या कैमरे से खींचें — यह आपके फ़ॉर्म में जुड़ता है और ऑफिस देखता है।', myForm: 'मेरा फ़ॉर्म · My form (PDF)', myFormLead: 'आपका भरा हुआ आवेदन फ़ॉर्म — A4, 2 पेज, फ़ोटो और कोड के साथ।',
      valid: 'मान्य', suspended: 'रोका गया', expired: 'समाप्त', revoked: 'रद्द', inactive: 'सक्रिय नहीं', validTill: '{d} तक मान्य',
      vcLead: 'QR स्कैन करते ही इसी नंबर पर WhatsApp खुलता है।', waOnCard: 'कार्ड पर छपने वाला WhatsApp नंबर', otherPhone: 'दूसरा फ़ोन (वैकल्पिक)', tagline: 'कंपनी के नाम के नीचे की लाइन',
      greeting: 'स्कैन पर तैयार संदेश', greetingHint: 'छोटा रखें (लगभग 3 शब्द) — लंबा संदेश छपे QR में नहीं जाता, ताकि QR आसानी से स्कैन हो।', theme: 'शैली', royal: 'शाही', gold: 'सुनहरा', night: 'रात', wave: 'लहर', minimal: 'सादा', save: 'सेव', saved: 'सेव हुआ — कार्ड अपडेट हुआ', shareWa: 'WhatsApp पर शेयर',
      available: 'निकालने लायक कमीशन', holding: 'आपके पास कंपनी का नकद', month: 'इस महीने की कमाई', withdraw: 'निकालें', payIn: 'कंपनी को भुगतान', statement: 'स्टेटमेंट', payout: 'भुगतान',
      passbook: 'पासबुक', requests: 'अनुरोध', none: 'अभी कुछ नहीं', amount: 'रकम', all: 'सब', note: 'टिप्पणी (वैकल्पिक)', send: 'अनुरोध भेजें', withdrawLead: 'ऑफिस यहाँ भेजेगा:', notSet: 'प्रोफ़ाइल में भुगतान विवरण जोड़ें',
      payLead: 'किसी भी UPI ऐप से भरें, फिर UTR भेजें।', payUpi: 'UPI ऐप से भरें', utr: 'UTR / संदर्भ', proof: 'स्क्रीनशॉट (वैकल्पिक)', purpose: 'किसलिए?', handover: 'मेरा जमा नकद', security: 'सिक्योरिटी डिपॉज़िट',
      method: 'माध्यम', sentOffice: 'भेजा — ऑफिस पुष्टि करेगा', from: 'से', to: 'तक', getPdf: 'PDF लें',
      commission: 'कमीशन', commission_void: 'कमीशन वापस', payout_e: 'आपको भुगतान', cash_due: 'नकद लिया', cash_handover: 'नकद जमा', adjustment: 'समायोजन',
      docs: 'मेरे दस्तावेज़', kyc: 'KYC', docFront: 'पहचान पत्र (आगे)', docBack: 'पहचान पत्र (पीछे) / पते का प्रमाण', replace: 'बदलें', addFile: 'जोड़ें', open: 'खोलें',
      photo: 'फ़ोटो', photoLead: 'आपके ID कार्ड पर यही फ़ोटो।', changePhoto: 'फ़ोटो बदलें', camera: 'कैमरा', details: 'विवरण', blood: 'ब्लड ग्रुप', emergency: 'आपातकालीन संपर्क', emName: 'नाम', emPhone: 'फ़ोन',
      dob: 'जन्म तिथि', bank: 'भुगतान विवरण', upi: 'UPI ID', holder: 'खाताधारक', account: 'खाता नंबर', ifsc: 'IFSC', esewa: 'eSewa', khalti: 'Khalti',
      security_t: 'लॉगिन और सुरक्षा', fpOn: 'अंगूठा / चेहरा लॉगिन चालू करें', fpLead: 'अगली बार बिना OTP अंगूठे से लॉगिन।', fpAdded: 'अंगूठा लॉगिन चालू', remove: 'हटाएँ',
      waLinked: 'आपके कोड से जुड़े WhatsApp', waHow: 'दूसरे WhatsApp से भेजें: LINK', signOut: 'लॉगआउट', lang: 'भाषा', office: 'ऑफिस', adminPanel: 'एडमिन पैनल',
      open_s: 'इंतज़ार', paid_s: 'भुगतान हुआ', declined_s: 'अस्वीकृत', confirmed_s: 'पुष्टि हुई', net: 'इंटरनेट नहीं — फिर कोशिश करें।', loading: 'खुल रहा है…' }
  };
  /* 30 Oct 2026 — every staff role gets a portal that fits it (owner: "staff, counter sabai lai
     ustai portal"): a Work tab with the pages their role opens instead of a wallet they do not have,
     and for a driver / conductor one big "Start bus location" button into the driver app. */
  var W2 = {
    en: { t_work: 'Work', work: 'My work', workLead: 'The pages your role opens. Sign in once with your office login.', noTools: 'Nothing extra for your role — your ID and documents are here.',
      busBtn: 'Start bus location', busSub: 'Opens the driver app, already signed in', busT: 'Share the bus location',
      busWhy: ['This phone\'s GPS sends where the bus is.', 'When Chrome asks for “Location”, tap Allow.', 'Keep the screen on and the phone on the charger while the trip runs — with the screen off the location stops.', 'Only the office and the passengers of this bus see it, and only until you tap END TRIP.'],
      busGo: 'Allow & open the driver app', busOff: 'The office switched off your driver app — call the office.', busPin: 'Another phone? Sign in there with your mobile + the PIN sent on WhatsApp.' },
    ne: { t_work: 'काम', work: 'मेरो काम', workLead: 'तपाईंको पदले खोल्ने पेजहरू। अफिस लगइनले एक पटक लगइन गर्नुहोस्।', noTools: 'तपाईंको पदका लागि थप पेज छैन — ID र कागजात यहीँ छन्।',
      busBtn: 'बस लोकेसन सुरु', busSub: 'ड्राइभर एप लगइन भएरै खुल्छ', busT: 'बसको लोकेसन पठाउनुहोस्',
      busWhy: ['बस कहाँ छ भनेर यो फोनको GPS ले पठाउँछ।', 'Chrome ले “Location / लोकेसन” अनुमति माग्दा Allow (अनुमति दिनुहोस्) थिच्नुहोस्।', 'यात्रा चलुन्जेल स्क्रिन खुला र फोन चार्जरमा राख्नुहोस् — स्क्रिन बन्द भए लोकेसन रोकिन्छ।', 'अफिस र यही बसका यात्रुले मात्र देख्छन्, END TRIP थिचेपछि लोकेसन जाँदैन।'],
      busGo: 'अनुमति दिएर ड्राइभर एप खोल्नुहोस्', busOff: 'अफिसले तपाईंको ड्राइभर एप बन्द गरेको छ — अफिसलाई फोन गर्नुहोस्।', busPin: 'अर्को फोनमा? मोबाइल नम्बर + WhatsApp मा आएको PIN ले लगइन गर्नुहोस्।' },
    hi: { t_work: 'काम', work: 'मेरा काम', workLead: 'आपकी भूमिका के पेज। ऑफिस लॉगिन से एक बार लॉगिन करें।', noTools: 'आपकी भूमिका के लिए और पेज नहीं — ID और दस्तावेज़ यहीं हैं।',
      busBtn: 'बस लोकेशन शुरू', busSub: 'ड्राइवर ऐप लॉगिन होकर खुलेगा', busT: 'बस की लोकेशन भेजें',
      busWhy: ['बस कहाँ है, यह इस फ़ोन का GPS भेजता है।', 'Chrome “Location” की अनुमति माँगे तो Allow दबाएँ।', 'यात्रा के दौरान स्क्रीन चालू और फ़ोन चार्जर पर रखें — स्क्रीन बंद होने पर लोकेशन रुक जाती है।', 'सिर्फ़ ऑफिस और इसी बस के यात्री देखते हैं, END TRIP के बाद लोकेशन नहीं जाती।'],
      busGo: 'अनुमति देकर ड्राइवर ऐप खोलें', busOff: 'ऑफिस ने आपका ड्राइवर ऐप बंद किया है — ऑफिस को फ़ोन करें।', busPin: 'दूसरे फ़ोन पर? मोबाइल + WhatsApp पर आया PIN डालें।' }
  };
  Object.keys(W2).forEach(function (l) { Object.keys(W2[l]).forEach(function (k) { W[l][k] = W2[l][k]; }); });
  /* 19 Nov 2026 (u5: AG-1 passengers + ₹/head, AG-2 withdraw by UPI / bank / QR, AG-5 help) */
  var W3 = {
    en: { heads: 'Passengers I brought', today: 'Today', thisMonth: 'This month', allTime: 'All time', pax: 'passengers', tickets: 'tickets', collected: 'Ticket value',
      branch: 'Bank & branch', perHead: 'Per passenger ₹', staffOnly: 'Staff — passenger count only, no commission', canNow: 'You can withdraw now',
      payHow: 'How should the office pay you?', m_upi: 'UPI ID', m_bank: 'Bank account', m_qr: 'QR', m_esewa: 'eSewa', m_khalti: 'Khalti',
      addPayout: 'Add a UPI ID or bank account in Profile, or upload your QR here.', qrUp: 'Upload bank / UPI QR', qrHave: 'QR saved — the office can pay to it', qrSee: 'See my QR',
      verified: 'Checked by the office', notVerified: 'Not yet checked by the office', needVerify: 'The office must check your payout details first — call the office.',
      help: 'Help', helpLead: 'Call or WhatsApp the office. Share the link to register a new agent.', call: 'Call office', waOffice: 'WhatsApp office',
      register: 'Register a new agent', shareMsg: 'Become an S Hari Global agent — register here:' },
    ne: { heads: 'मैले ल्याएका यात्रु', today: 'आज', thisMonth: 'यो महिना', allTime: 'सुरुदेखि', pax: 'जना', tickets: 'टिकट', collected: 'बिक्री',
      branch: 'बैंक र शाखा', perHead: 'प्रति यात्रु ₹', staffOnly: 'स्टाफ — यात्रु गन्ती मात्र, कमिसन छैन', canNow: 'अहिले निकाल्न मिल्ने',
      payHow: 'अफिसले कसरी पठाओस्?', m_upi: 'UPI ID', m_bank: 'बैंक खाता', m_qr: 'QR', m_esewa: 'eSewa', m_khalti: 'Khalti',
      addPayout: 'प्रोफाइलमा UPI ID वा बैंक खाता थप्नुहोस्, वा यहीँ QR अपलोड गर्नुहोस्।', qrUp: 'बैंक / UPI QR अपलोड', qrHave: 'QR सेभ भयो — अफिसले यसैमा पठाउन सक्छ', qrSee: 'मेरो QR हेर्नुहोस्',
      verified: 'अफिसले जाँचेको', notVerified: 'अफिसले अझै जाँचेको छैन', needVerify: 'पहिले अफिसले भुक्तानी विवरण जाँच्नुपर्छ — अफिसलाई फोन गर्नुहोस्।',
      help: 'मद्दत', helpLead: 'अफिसलाई फोन वा WhatsApp गर्नुहोस्। नयाँ एजेन्ट दर्ता गर्ने लिंक सेयर गर्नुहोस्।', call: 'अफिसलाई फोन', waOffice: 'अफिस WhatsApp',
      register: 'नयाँ एजेन्ट दर्ता', shareMsg: 'S Hari Global को एजेन्ट बन्नुहोस् — यहाँ दर्ता गर्नुहोस्:' },
    hi: { heads: 'मेरे लाए यात्री', today: 'आज', thisMonth: 'इस महीने', allTime: 'शुरू से', pax: 'यात्री', tickets: 'टिकट', collected: 'बिक्री',
      branch: 'बैंक और शाखा', perHead: 'प्रति यात्री ₹', staffOnly: 'स्टाफ — सिर्फ़ यात्री गिनती, कमीशन नहीं', canNow: 'अभी निकाल सकते हैं',
      payHow: 'ऑफिस कैसे भेजे?', m_upi: 'UPI ID', m_bank: 'बैंक खाता', m_qr: 'QR', m_esewa: 'eSewa', m_khalti: 'Khalti',
      addPayout: 'प्रोफ़ाइल में UPI ID या बैंक खाता जोड़ें, या यहीं QR अपलोड करें।', qrUp: 'बैंक / UPI QR अपलोड', qrHave: 'QR सेव हुआ — ऑफिस इसी पर भेज सकता है', qrSee: 'मेरा QR देखें',
      verified: 'ऑफिस ने जाँचा', notVerified: 'ऑफिस ने अभी नहीं जाँचा', needVerify: 'पहले ऑफिस भुगतान विवरण जाँचे — ऑफिस को फ़ोन करें।',
      help: 'मदद', helpLead: 'ऑफिस को फ़ोन या WhatsApp करें। नए एजेंट के रजिस्ट्रेशन का लिंक शेयर करें।', call: 'ऑफिस को फ़ोन', waOffice: 'ऑफिस WhatsApp',
      register: 'नया एजेंट रजिस्ट्रेशन', shareMsg: 'S Hari Global के एजेंट बनें — यहाँ रजिस्टर करें:' }
  };
  Object.keys(W3).forEach(function (l) { Object.keys(W3[l]).forEach(function (k) { W[l][k] = W3[l][k]; }); });
  /* bank2 (30 Nov 2026): the merged "Pay company" sheet - in the page's own language (ने / हि / EN) */
  var W4 = {
    en: { pmClosed: 'Pay company is not open for this account', pmLead: 'Pay, then send the UTR / transaction id; the office checks the bank and confirms.',
      pmRef: 'Your reference', pmUtr: 'UTR / transaction id (required)', pmPaidOn: 'Paid on', pmSend: 'Send to the office', pmNote: 'Note',
      pmRemarks: 'Write in the remarks', pmBank: 'Company bank account', pmNoWay: 'No way to pay is set up yet — ask the office.', pmNeedUtr: 'Enter the UTR / transaction id' },
    ne: { pmClosed: 'यो खाताबाट कम्पनीलाई तिर्ने सुविधा छैन', pmLead: 'तिरेपछि UTR / Transaction ID पठाउनुहोस्; अफिसले बैंकमा हेरेर पुष्टि गर्छ।',
      pmRef: 'तपाईंको सन्दर्भ', pmUtr: 'UTR / Transaction ID (अनिवार्य)', pmPaidOn: 'तिरेको मिति', pmSend: 'अफिसलाई पठाउनुहोस्', pmNote: 'नोट',
      pmRemarks: 'Remarks मा लेख्नुहोस्', pmBank: 'कम्पनीको बैंक खाता', pmNoWay: 'भुक्तानी तरिका सेट भएको छैन — अफिसलाई सोध्नुहोस्।', pmNeedUtr: 'UTR / Transaction ID लेख्नुहोस्' },
    hi: { pmClosed: 'इस खाते से कंपनी को भुगतान की सुविधा नहीं है', pmLead: 'भुगतान के बाद UTR / Transaction ID भेजें; ऑफिस बैंक में देखकर पुष्टि करेगा।',
      pmRef: 'आपका संदर्भ', pmUtr: 'UTR / Transaction ID (ज़रूरी)', pmPaidOn: 'भुगतान की तारीख', pmSend: 'ऑफिस को भेजें', pmNote: 'नोट',
      pmRemarks: 'Remarks में लिखें', pmBank: 'कंपनी का बैंक खाता', pmNoWay: 'भुगतान का तरीका सेट नहीं है — ऑफिस से पूछें।', pmNeedUtr: 'UTR / Transaction ID लिखें' }
  };
  Object.keys(W4).forEach(function (l) { Object.keys(W4[l]).forEach(function (k) { W[l][k] = W4[l][k]; }); });
  /* the help card's own label is always bilingual: 'मद्दत · Help' */
  function helpTitle() { return t('help') === 'Help' ? 'मद्दत · Help' : t('help') + ' · Help'; }
  var lang = (function () { try { var s = localStorage.getItem('ap_lang'); if (s && W[s]) return s; } catch (e) {} var n = (navigator.language || 'en').toLowerCase(); return n.indexOf('ne') === 0 ? 'ne' : (n.indexOf('hi') === 0 ? 'hi' : 'en'); })();
  var t = function (k) { return (W[lang] && W[lang][k]) || W.en[k] || k; };
  var S = { me: null, wallet: null, tab: (location.hash || '#id').slice(1) };
  var TABS = [['id', 'idcard'], ['card', 'card'], ['wallet', 'wallet'], ['docs', 'doc'], ['me', 'user']];
  /* agents (and anyone who holds company money) see the wallet; other staff see their Work tab */
  function tabs() { var w = S.me && S.me.portal && !S.me.portal.walletOn; return TABS.map(function (x) { return w && x[0] === 'wallet' ? ['work', 'work'] : x; }); }
  function portal() { return (S.me && S.me.portal) || { walletOn: true, tools: [], crew: null }; }
  var ICON = {
    idcard: '<svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="11" r="2.5"/><path d="M5.5 17c.8-2 2-3 3.5-3s2.7 1 3.5 3M15 10h3M15 13.5h3"/></svg>',
    card: '<svg viewBox="0 0 24 24"><rect x="2.5" y="5.5" width="19" height="13" rx="2.5"/><path d="M6 10h6M6 13.5h4M15.5 9.5h3v3h-3z"/></svg>',
    wallet: '<svg viewBox="0 0 24 24"><path d="M4 7.5V18a2 2 0 0 0 2 2h13a1 1 0 0 0 1-1v-3"/><path d="M4 7.5A2.5 2.5 0 0 1 6.5 5H17v2.5"/><path d="M20 10.5h-4a2 2 0 0 0 0 4h4z"/></svg>',
    doc: '<svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/></svg>',
    user: '<svg viewBox="0 0 24 24"><circle cx="12" cy="8.5" r="3.5"/><path d="M5 20c1.3-3.4 3.8-5 7-5s5.7 1.6 7 5"/></svg>',
    work: '<svg viewBox="0 0 24 24"><rect x="3" y="7" width="18" height="13" rx="2.5"/><path d="M8.5 7V5.5A1.5 1.5 0 0 1 10 4h4a1.5 1.5 0 0 1 1.5 1.5V7M3 12.5h18"/></svg>'
  };

  function api(action, body, isForm) {
    var opt = { method: body ? 'POST' : 'GET', credentials: 'same-origin', headers: { 'X-CSRF-Token': C.csrf, 'Accept': 'application/json' } };
    if (body && !isForm) { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
    if (body && isForm) opt.body = body;
    return fetch(C.api + '?a=' + action, opt).then(function (r) {
      if (r.status === 401) { C.signed = false; renderLogin(); return { ok: false, error: '' }; }
      return r.json().catch(function () { return { ok: false, error: t('net') }; });
    }, function () { return { ok: false, error: t('net') }; });
  }
  function toast(m, bad) { var el = $('#toast'); el.textContent = m; el.className = 'ap-toast on' + (bad ? ' bad' : ''); clearTimeout(toast.x); toast.x = setTimeout(function () { el.className = 'ap-toast'; }, bad ? 4000 : 2200); }
  function busy(b, on) { if (!b) return; if (on) { b.dataset.l = b.innerHTML; b.disabled = true; b.innerHTML = '<span class="ap-spin"></span>'; } else { b.disabled = false; if (b.dataset.l) b.innerHTML = b.dataset.l; } }
  function sheet(html) { $('#sheetBody').innerHTML = html; $('#sheet').classList.add('on'); $('#sheet').setAttribute('aria-hidden', 'false'); }
  function closeSheet() { $('#sheet').classList.remove('on'); $('#sheet').setAttribute('aria-hidden', 'true'); }
  $('#sheet .scrim').addEventListener('click', closeSheet);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeSheet(); });

  function setLang() {
    document.documentElement.lang = lang;
    $$('.ap-lang button').forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.lang === lang ? 'true' : 'false'); });
  }
  $$('.ap-lang button').forEach(function (b) { b.addEventListener('click', function () { lang = b.dataset.lang; try { localStorage.setItem('ap_lang', lang); } catch (e) {} setLang(); C.signed ? (renderTabs(), render()) : renderLogin(); }); });

  /* ======================= sign in ======================= */
  function renderLogin() {
    // 30 Oct 2026 (one door): signing in happens at /admin/login.php for everybody; it brings you back here
    if (C.oneDoor) { location.href = (C.staffLogin || '/admin/login.php') + '?back=me'; return; }
    $('#tabs').hidden = true;
    $('#heroT').textContent = t('signIn'); $('#heroS').textContent = C.company;
    var fp = window.PublicKeyCredential ? '<div class="ap-or">·</div><button type="button" class="ap-btn ghost block" id="fpLogin">🔐 ' + esc(t('fp')) + '</button>' : '';
    $('#app').innerHTML = '<section class="ap-card"><h2>' + esc(t('signIn')) + '</h2><p class="lead">' + esc(t('signLead')) + '</p>'
      + '<label class="ap-field"><span>' + esc(t('code')) + '</span><input class="ap-in" id="lc" placeholder="SHG-0027" autocomplete="username" autocapitalize="characters"></label>'
      + '<label class="ap-field"><span>' + esc(t('mobile')) + '</span><input class="ap-in" id="lm" type="tel" inputmode="numeric" autocomplete="tel-national" placeholder="98XXXXXXXX"></label>'
      + '<button type="button" class="ap-btn wa block" id="lsend">💬 ' + esc(t('sendCode')) + '</button>'
      + '<div id="lotp" hidden><label class="ap-field" style="margin-top:14px"><span>' + esc(t('otp')) + '</span><input class="ap-in ap-mono" id="lo" inputmode="numeric" autocomplete="one-time-code" maxlength="6" style="letter-spacing:.4em;font-size:22px;text-align:center"></label>'
      + '<button type="button" class="ap-btn block" id="lverify">' + esc(t('verify')) + '</button></div>' + fp + '</section>'
      + '<section class="ap-card"><a class="ap-btn ghost block" href="' + esc(C.staffLogin) + '">🏢 ' + esc(t('staff')) + '</a>'
      + '<p style="text-align:center;margin:14px 0 0"><a href="' + esc(C.join) + '">' + esc(t('apply')) + ' →</a></p></section>';
    $('#lsend').addEventListener('click', function () {
      var b = this; busy(b, true);
      api('login_otp_start', { code: $('#lc').value, mobile: $('#lm').value }).then(function (r) { busy(b, false); if (!r.ok) { toast(r.error || t('net'), true); return; } $('#lotp').hidden = false; $('#lo').focus(); });
    });
    $('#lverify').addEventListener('click', function () {
      var b = this; busy(b, true);
      api('login_otp_verify', { code: $('#lc').value, mobile: $('#lm').value, otp: $('#lo').value }).then(function (r) {
        busy(b, false); if (!r.ok) { toast(r.error || t('net'), true); return; }
        if (r.data && r.data.choose) { renderPick(r.data.choose); return; }   // one WhatsApp number, several IDs
        C.csrf = r.data.csrf; C.signed = true; start();
      });
    });
    var fb = $('#fpLogin'); if (fb) fb.addEventListener('click', function () { passkeyLogin(this); });
  }
  /** 30 Oct 2026: the WhatsApp code proved the number; it carries several IDs — which one? */
  function renderPick(list) {
    $('#app').innerHTML = '<section class="ap-card"><h2>🪪 ' + esc(t('pickQ')) + '</h2><p class="lead">' + esc(t('pickLead')) + '</p>'
      + list.map(function (c) {
        return '<button type="button" class="ap-btn ghost block" style="margin-top:10px;justify-content:flex-start;text-align:left" data-pick="' + (+c.id) + '">'
          + '<b>' + esc(c.name) + '</b>&nbsp;· <span class="ap-mono">' + esc(c.code || ('#' + c.id)) + '</span>&nbsp;· ' + esc(c.designation || c.role) + '</button>';
      }).join('') + '</section>';
    $$('[data-pick]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        busy(btn, true);
        api('login_pick', { id: +btn.dataset.pick }).then(function (r) {
          busy(btn, false);
          if (!r.ok) { toast(r.error || t('net'), true); renderLogin(); return; }
          C.csrf = r.data.csrf; C.signed = true; start();
        });
      });
    });
  }

  /* ---- passkeys (WebAuthn) ---- */
  var b64u = { enc: function (buf) { var s = String.fromCharCode.apply(null, new Uint8Array(buf)); return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); },
               dec: function (s) { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '='; var b = atob(s), a = new Uint8Array(b.length); for (var i = 0; i < b.length; i++) a[i] = b.charCodeAt(i); return a.buffer; } };
  function passkeyLogin(btn) {
    busy(btn, true);
    api('pk_login_options', {}).then(function (r) {
      if (!r.ok) { busy(btn, false); toast(r.error, true); return; }
      var o = r.data; o.challenge = b64u.dec(o.challenge);
      return navigator.credentials.get({ publicKey: o }).then(function (cred) {
        return api('pk_login_verify', { credential: { id: cred.id, clientDataJSON: b64u.enc(cred.response.clientDataJSON), authenticatorData: b64u.enc(cred.response.authenticatorData), signature: b64u.enc(cred.response.signature) } });
      }).then(function (v) { busy(btn, false); if (!v.ok) { toast(v.error, true); return; } C.csrf = v.data.csrf; C.signed = true; start(); });
    }).catch(function (e) { busy(btn, false); toast(String(e && e.message || e), true); });
  }
  function passkeyAdd(btn) {
    busy(btn, true);
    api('pk_reg_options', {}).then(function (r) {
      if (!r.ok) { busy(btn, false); toast(r.error, true); return; }
      var o = r.data; o.challenge = b64u.dec(o.challenge); o.user.id = b64u.dec(o.user.id);
      o.excludeCredentials = (o.excludeCredentials || []).map(function (c) { return { type: 'public-key', id: b64u.dec(c.id) }; });
      return navigator.credentials.create({ publicKey: o }).then(function (cred) {
        return api('pk_reg_verify', { credential: { id: cred.id, clientDataJSON: b64u.enc(cred.response.clientDataJSON), attestationObject: b64u.enc(cred.response.attestationObject) } });
      }).then(function (v) { busy(btn, false); if (!v.ok) { toast(v.error, true); return; } toast('✓ ' + t('fpAdded')); load(); });
    }).catch(function (e) { busy(btn, false); toast(String(e && e.message || e), true); });
  }

  /* ======================= signed in ======================= */
  function start() { load(); }
  function load() {
    return Promise.all([api('me'), api('wallet')]).then(function (r) {
      if (!r[0].ok) { if (C.signed) toast(r[0].error || t('net'), true); return; }
      S.me = r[0].data; S.wallet = r[1].ok ? r[1].data : null; C.csrf = S.me.csrf || C.csrf;
      var m = S.me.member;
      $('#who').textContent = (m.idNo || '') + (m.idNo ? ' · ' : '') + m.designation;
      $('#heroT').textContent = t('hi') + ', ' + (m.name.split(' ')[0] || '');
      $('#heroS').innerHTML = '<span class="ap-status ' + esc(m.status) + '">● ' + esc(t(m.status)) + '</span>' + (m.validUntil ? ' &nbsp;<span style="opacity:.8">' + esc(t('validTill').replace('{d}', fmtDate(m.validUntil))) + '</span>' : '');
      renderTabs(); render();
    });
  }
  function fmtDate(d) { try { return new Date(d.replace(' ', 'T')).toLocaleDateString(lang === 'en' ? 'en-IN' : (lang === 'hi' ? 'hi-IN' : 'ne-NP'), { day: 'numeric', month: 'short', year: 'numeric' }); } catch (e) { return d; } }
  function renderTabs() {
    var tb = $('#tabs'); tb.hidden = false;
    var tl = tabs();
    if (!tl.some(function (x) { return x[0] === S.tab; })) S.tab = 'id';
    tb.innerHTML = tl.map(function (x) { return '<button type="button" role="tab" data-tab="' + x[0] + '" aria-selected="' + (S.tab === x[0]) + '">' + ICON[x[1]] + '<span>' + esc(t('t_' + x[0])) + '</span></button>'; }).join('');
    $$('#tabs button').forEach(function (b) { b.addEventListener('click', function () { S.tab = b.dataset.tab; history.replaceState(null, '', '#' + S.tab); renderTabs(); render(); window.scrollTo(0, 0); }); });
  }
  function render() {
    if (!S.me) return;
    var f = { id: tabId, card: tabCard, wallet: tabWallet, work: tabWork, docs: tabDocs, me: tabMe }[S.tab] || tabId;
    $('#app').innerHTML = f();
    bindTab();
  }

  /* ---- ID ---- */
  function tabId() {
    var c = S.me.cards, v = '&t=' + Date.now();
    return busCard() + '<section class="ap-card" style="padding:18px 14px"><div class="ap-cardview"><div class="ap-flip" id="flip" role="button" tabindex="0" aria-label="' + esc(t('tapFlip')) + '">'
      + '<div class="face"><img alt="ID card front" src="' + esc(c['id-front'] + v) + '" width="540" height="856"></div>'
      + '<div class="face b"><img alt="ID card back" src="' + esc(c['id-back'] + v) + '" width="540" height="856"></div></div></div>'
      + '<p class="ap-hint" style="text-align:center;margin-top:12px">↻ ' + esc(t('tapFlip')) + '</p>'
      + '<div class="ap-actions"><a class="ap-btn ghost sm" href="' + esc(c['id-front']) + '&dl=1">⬇ ' + esc(t('download')) + '</a>'
      + '<a class="ap-btn ghost sm" href="' + esc(c['id-back']) + '&dl=1">⬇ ' + esc(t('download')) + ' (2)</a>'
      + '<a class="ap-btn ghost sm" href="/me/print.php" target="_blank" rel="noopener">🖨 ' + esc(t('print')) + '</a>'
      + '<button type="button" class="ap-btn ghost sm" data-copy="' + esc(S.me.verify) + '">🔗 ' + esc(t('verifyLink')) + '</button></div>'
      /* 31 Oct 2026 (owner: "afno portal kholera agent staff le sabai chhapauna milos"): every card in one PDF */
      + '<div class="ap-actions"><a class="ap-btn sm" href="/api/agentpro-card.php?pdf=1" target="_blank" rel="noopener">⬇ ' + esc(t('allCards')) + '</a></div>'
      + myFormBtn() + '</section>'
      + quickNav() + headsCard() + helpCard();
  }
  /* 19 Nov 2026 (AG-1 / AG-3): passengers this member brought — today, this month, all time — and
     the ₹ per passenger the office set (staff: count only). Same rule as the office's Ticket Statement. */
  function headsCard() {
    var w = S.wallet; if (!w || !w.heads) return '';
    var h = w.heads, ph = w.perHead || {};
    var cell = function (lbl, x) {
      x = x || {};
      return '<div style="min-width:0"><div class="ap-caps">' + esc(lbl) + '</div><div style="font-size:22px;font-weight:700;line-height:1.2">' + (+x.heads || 0)
        + ' <small style="font-size:13px;font-weight:600">' + esc(t('pax')) + '</small></div>'
        + '<small class="ap-hint" style="display:block;font-size:12px;overflow-wrap:anywhere">' + (+x.tickets || 0) + ' ' + esc(t('tickets')) + ' · ' + esc(t('collected')) + ' ' + money(x.sales != null ? x.sales : x.collected) + '</small></div>';
    };
    return '<section class="ap-card"><h3 style="margin:0 0 10px">🧍 ' + esc(t('heads')) + '</h3>'
      + '<div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px">' + cell(t('today'), h.today) + cell(t('thisMonth'), h.month) + cell(t('allTime'), h.all) + '</div>'
      + '<p class="ap-hint" style="margin:10px 0 0">' + (w.staffOnly ? esc(t('staffOnly'))
        : '<b>' + esc(t('perHead')) + '</b> · ' + esc(ph.label || '') + (h.month && h.month.commission ? ' · ' + esc(t('commission')) + ' ' + money(h.month.commission) : '')) + '</p></section>';
  }
  /* 19 Nov 2026 (AG-5): 'मद्दत · Help' — call / WhatsApp the office (a Nepal member: the Nepal office
     when its number is set), and share the link that registers a new agent. */
  function helpCard() {
    var h = S.me && S.me.help; if (!h) return '';
    return '<section class="ap-card"><h3 style="margin:0 0 6px">🆘 ' + esc(helpTitle()) + '</h3><p class="lead" style="margin:0 0 10px">' + esc(t('helpLead')) + '</p>'
      + '<div class="ap-actions" style="margin:0">'
      + (h.call ? '<a class="ap-btn sm" href="tel:' + esc(h.call) + '">📞 ' + esc(t('call')) + '</a>' : '')
      + (h.wa ? '<a class="ap-btn wa sm" href="https://wa.me/' + esc(h.wa) + '" target="_blank" rel="noopener">💬 ' + esc(t('waOffice')) + '</a>' : '')
      + (h.joinUrl ? '<button type="button" class="ap-btn ghost sm" id="shareJoin">🔗 नयाँ एजेन्ट दर्ता · Register</button>' : '')
      + (S.me && S.me.bookLink ? '<button type="button" class="ap-btn wa sm" id="shareBook">🎫 मेरो बुकिङ लिंक · My booking link</button>' : '') + '</div>'
      + (h.callDisplay ? '<p class="ap-hint" style="margin:8px 0 0">' + esc(t('office')) + ': ' + esc(h.callDisplay) + '</p>' : '') + '</section>';
  }
  /* 19 Nov 2026: the agent's own WhatsApp booking link - the customer fills the form, the ticket is credited to this agent */
  function shareBook() {
    var u = S.me && S.me.bookLink; if (!u) return;
    var text = 'S Hari Global — WhatsApp बाट टिकट बुक गर्नुहोस् (नाम, मोबाइल, चढ्ने ठाउँ, मिति भरेर Send):';
    if (navigator.share) { navigator.share({ title: 'S Hari Global', text: text, url: u }).catch(function () {}); return; }
    window.open('https://wa.me/?text=' + encodeURIComponent(text + ' ' + u), '_blank');
  }
  function shareJoin() {
    var h = S.me && S.me.help; if (!h || !h.joinUrl) return;
    var text = t('shareMsg');
    if (navigator.share) { navigator.share({ title: t('register'), text: text, url: h.joinUrl }).catch(function () {}); return; }
    window.open('https://wa.me/?text=' + encodeURIComponent(text + ' ' + h.joinUrl), '_blank');
  }
  /* 30 Oct 2026 (owner: "afnai bhareko digital form download"): the filled A4 form, /me/form.php */
  function myFormBtn() {
    return '<div class="ap-actions"><a class="ap-btn block" href="/me/form.php?auto=pdf" target="_blank" rel="noopener">📄 ' + esc(t('myForm')) + '</a>'
      + '<a class="ap-btn ghost sm" href="/me/form.php" target="_blank" rel="noopener">👁 ' + esc(t('print')) + '</a></div>'
      + '<p class="ap-hint" style="text-align:center">' + esc(t('myFormLead')) + '</p>';
  }
  /* driver / conductor: the one big button (top of ID and Work) */
  function busCard() {
    var cr = portal().crew;
    if (!cr) return '';
    if (cr.linked && !cr.active) return '<section class="ap-card"><div class="ap-note warn">🚌 ' + esc(t('busOff')) + '</div></section>';
    return '<section class="ap-card" style="padding:14px"><button type="button" class="ap-btn gold block" data-bus="1" style="min-height:76px;font-size:20px;line-height:1.25;flex-direction:column;gap:2px">🚌 '
      + esc(t('busBtn')) + '<small style="display:block;font-size:13px;font-weight:600;opacity:.85;margin-top:4px">' + esc(t('busSub')) + '</small></button>'
      + '<p class="ap-hint" style="text-align:center;margin:10px 0 0">' + esc(t('busPin')) + '</p></section>';
  }
  function toolList() {
    var tl = portal().tools || [];
    if (!tl.length) return '<p class="ap-hint">' + esc(t('noTools')) + '</p>';
    return '<ul class="ap-pass">' + tl.map(function (x) {
      return '<li><span class="ic q blue">' + esc(x.icon) + '</span><span class="t"><b>' + esc(lang === 'en' ? x.en : x.ne) + '</b><small>' + esc(lang === 'en' ? x.ne : x.en) + '</small></span>'
        + '<a class="ap-btn ghost sm" href="' + esc(x.href) + '">' + esc(t('open')) + ' →</a></li>';
    }).join('') + '</ul>';
  }
  function tabWork() {
    return busCard() + '<section class="ap-card"><h2>' + esc(t('work')) + '</h2><p class="lead">' + esc(t('workLead')) + '</p>' + toolList() + '</section>'
      + headsCard() + '<section class="ap-card">' + myFormBtn() + '</section>' + helpCard();
  }
  function quickNav() {
    if (!portal().walletOn) {
      return '<section class="ap-card"><div class="ap-row" style="justify-content:space-between"><h3 style="margin:0">' + esc(t('work')) + '</h3>'
        + '<button type="button" class="ap-btn sm" data-go="work">' + esc(t('t_work')) + ' →</button></div>' + toolList() + '</section>';
    }
    var b = S.wallet ? S.wallet.balances : { commission: 0, cash: 0 };
    /* 31 Oct 2026 (owner: "counter mode bata ticket katna, chalani, ticket management, seat shift"): an
       agent's counter tools sit under the wallet too — before this only staff without a wallet saw them. */
    return '<section class="ap-card"><div class="ap-row" style="justify-content:space-between"><div><div class="ap-caps">' + esc(t('available')) + '</div><div style="font-size:26px;font-weight:700">' + money(b.commission) + '</div></div>'
      + '<button type="button" class="ap-btn sm" data-go="wallet">' + esc(t('t_wallet')) + ' →</button></div></section>'
      + ((portal().tools || []).length ? '<section class="ap-card"><h3 style="margin:0 0 8px">' + esc(t('work')) + '</h3>' + toolList() + '</section>' : '');
  }

  /* ---- Visiting card ---- */
  function tabCard() {
    var m = S.me.member, c = S.me.cards, v = '&t=' + Date.now();
    var themes = ['royal', 'gold', 'night', 'wave', 'minimal'].map(function (x) { return '<button type="button" class="ap-chip" data-theme="' + x + '" aria-pressed="' + (m.theme === x) + '">' + esc(t(x)) + '</button>'; }).join('');
    return '<section class="ap-card"><p class="lead">' + esc(t('vcLead')) + '</p>'
      + '<div class="ap-vc"><img alt="Visiting card front" src="' + esc(c['vc-front'] + v) + '" width="889" height="508"></div>'
      + '<div class="ap-vc" style="margin-top:12px"><img alt="Visiting card back" src="' + esc(c['vc-back'] + v) + '" width="889" height="508"></div>'
      + '<div class="ap-actions"><button type="button" class="ap-btn wa sm" id="shareVc">💬 ' + esc(t('shareWa')) + '</button>'
      + '<a class="ap-btn ghost sm" href="' + esc(c['vc-front']) + '&dl=1">⬇ ' + esc(t('download')) + '</a>'
      + '<a class="ap-btn ghost sm" href="' + esc(c['vc-back']) + '&dl=1">⬇ ' + esc(t('download')) + ' (2)</a>'
      + '<a class="ap-btn ghost sm" href="/me/print.php?only=vc" target="_blank" rel="noopener">🖨 ' + esc(t('print')) + '</a>'
      + '<button type="button" class="ap-btn ghost sm" data-copy="' + esc(S.me.share) + '">🔗 ' + esc(t('copy')) + '</button></div></section>'
      + '<section class="ap-card"><form id="vcForm"><label class="ap-field"><span>' + esc(t('waOnCard')) + '</span><input class="ap-in" name="vc_whatsapp" type="tel" value="' + esc(m.waDisplay) + '" placeholder="+91 98765 43210"></label>'
      + '<label class="ap-field"><span>' + esc(t('otherPhone')) + '</span><input class="ap-in" name="vc_phone" type="tel" value="' + esc(m.call !== m.wa ? m.callDisplay : '') + '"></label>'
      + '<label class="ap-field"><span>' + esc(t('tagline')) + '</span><input class="ap-in" name="vc_tagline" maxlength="120" value="' + esc(m.tagline) + '"></label>'
      + '<label class="ap-field"><span>' + esc(t('greeting')) + '</span><input class="ap-in" name="vc_greeting" maxlength="160" value="' + esc(m.greeting) + '"><small class="ap-hint">' + esc(t('greetingHint')) + '</small></label>'
      + '<div class="ap-field"><span>' + esc(t('theme')) + '</span><div class="ap-chips" id="themes">' + themes + '</div></div>'
      + '<button type="submit" class="ap-btn block">' + esc(t('save')) + '</button></form></section>';
  }

  /* ---- Wallet ---- */
  function tabWallet() {
    var w = S.wallet;
    if (!w) return '<section class="ap-card">' + esc(t('net')) + '</section>';
    var b = w.balances, s = w.summary;
    var rows = (w.entries || []).map(entryRow).join('') || '<li><span class="t"><small>' + esc(t('none')) + '</small></span></li>';
    var req = (w.payouts || []).map(function (r) { return reqRow('💸', t('withdraw') + (r.to ? ' · ' + r.to : ''), r.amount, r.status, r.at, r.note); })
      .concat((w.deposits || []).map(function (r) { return reqRow('💵', t('payIn') + (r.ref ? ' · ' + r.ref : '') + (r.utr ? ' · ' + r.utr : ''), r.shown || r.amount, r.status, r.at, (r.label ? r.label + (r.note ? ' · ' : '') : '') + (r.note || '')); })).join('');
    return '<section class="ap-money"><div class="lbl">' + esc(t('available')) + '</div><div class="amt">' + money(b.commission) + '</div>'
      + '<div class="sub"><span>' + esc(t('holding')) + ' <b>' + money(b.cash) + '</b></span><span>' + esc(t('month')) + ' <b>' + money(s.earnedMonth) + '</b></span></div></section>'
      + '<div class="ap-quick"><button type="button" data-sheet="withdraw"><span class="q blue">↗</span>' + esc(t('withdraw')) + '</button>'
      + '<button type="button" data-sheet="pay"><span class="q green">₹</span>' + esc(t('payIn')) + '</button>'
      + '<button type="button" data-sheet="statement"><span class="q gold">📄</span>' + esc(t('statement')) + '</button>'
      + '<button type="button" data-go="me"><span class="q violet">🏦</span>' + esc(t('payout')) + '</button></div>'
      + headsCard()
      + (req ? '<section class="ap-card"><h3>' + esc(t('requests')) + '</h3><ul class="ap-pass">' + req + '</ul></section>' : '')
      + '<section class="ap-card"><h3>' + esc(t('passbook')) + '</h3><ul class="ap-pass">' + rows + '</ul></section>';
  }
  function entryRow(e) {
    var cash = e.account === 'cash', plus = e.amount >= 0;
    var ic = cash ? (plus ? ['🔸', 'gold'] : ['✅', 'green']) : (plus ? ['＋', 'green'] : ['↗', 'blue']);
    var label = t(e.type === 'payout' ? 'payout_e' : e.type);
    return '<li><span class="ic q ' + ic[1] + '">' + ic[0] + '</span><span class="t"><b>' + esc(label) + '</b><small>' + esc(fmtDate(e.at)) + (e.ref ? ' · ' + esc(e.ref) : '') + (e.note ? ' · ' + esc(e.note) : '') + '</small></span>'
      + '<span class="a ' + (cash ? 'cash' : (plus ? 'plus' : 'minus')) + '">' + (plus ? '+' : '−') + money(e.amount) + '</span></li>';
  }
  function reqRow(ic, label, amt, status, at, note) {
    return '<li><span class="ic q blue">' + ic + '</span><span class="t"><b>' + esc(label) + '</b><small>' + esc(fmtDate(at)) + (note ? ' · ' + esc(note) : '') + '</small></span>'
      + '<span style="text-align:right"><span class="a">' + (typeof amt === 'string' ? esc(amt) : money(amt)) + '</span><br><span class="ap-pill ' + esc(status) + '">' + esc(t(status + '_s')) + '</span></span></li>';
  }
  /* 19 Nov 2026 (AG-2): withdraw works for every agent — pick how the office pays (UPI ID, bank account
     or an uploaded bank / UPI QR, only what is saved), up to what can be withdrawn now. The office pays
     by hand and types the UTR; nothing is paid automatically. */
  function sheetWithdraw() {
    var w = S.wallet, due = w.available != null ? +w.available : +w.balances.commission;
    var ms = w.payoutMethods || [], pm = ms.length ? ms[0].method : '';
    if (w.payoutVerified === false) {
      sheet('<h2>' + esc(t('withdraw')) + '</h2><div class="ap-note warn">' + esc(t('needVerify')) + '</div>' + helpCard());
      var sj = $('#sheet #shareJoin'); if (sj) sj.addEventListener('click', shareJoin);
      var sb1 = $('#sheet #shareBook'); if (sb1) sb1.addEventListener('click', shareBook);
      return;
    }
    var chips = ms.map(function (m, i) { return '<button type="button" class="ap-chip" data-pm="' + esc(m.method) + '" aria-pressed="' + (i === 0) + '">' + esc(t('m_' + m.method)) + '</button>'; }).join('');
    sheet('<h2>' + esc(t('withdraw')) + '</h2>'
      + '<p class="lead">' + esc(t('canNow')) + ' <b>' + money(due) + '</b></p>'
      + '<div class="ap-field"><span>' + esc(t('payHow')) + '</span>' + (ms.length ? '<div class="ap-chips">' + chips + '</div><p class="ap-hint" id="wto" style="overflow-wrap:anywhere">' + esc(ms[0].to) + '</p>' : '<div class="ap-note warn">' + esc(t('addPayout')) + '</div>') + '</div>'
      + '<label class="ap-btn ghost sm" style="position:relative;margin-bottom:12px">🖼 ' + esc(t('qrUp')) + '<input type="file" accept="image/*" id="wqr" style="position:absolute;inset:0;opacity:0"></label>'
      + '<label class="ap-field"><span>' + esc(t('amount')) + '</span><input class="ap-in" id="wa" type="number" inputmode="decimal" min="1" max="' + due + '" value="' + (due > 0 ? due : '') + '"></label>'
      + '<div class="ap-chips" style="margin-bottom:12px">' + [500, 1000, 2000].filter(function (x) { return x < due; }).map(function (x) { return '<button type="button" class="ap-chip" data-amt="' + x + '">' + money(x) + '</button>'; }).join('')
      + (due > 0 ? '<button type="button" class="ap-chip" data-amt="' + due + '">' + esc(t('all')) + ' ' + money(due) + '</button>' : '') + '</div>'
      + '<label class="ap-field"><span>' + esc(t('note')) + '</span><input class="ap-in" id="wn" maxlength="200"></label>'
      + '<button type="button" class="ap-btn block" id="wgo"' + (ms.length && due > 0 ? '' : ' disabled') + '>' + esc(t('send')) + '</button>');
    $$('#sheet [data-amt]').forEach(function (c) { c.addEventListener('click', function () { $('#wa').value = c.dataset.amt; }); });
    $$('#sheet [data-pm]').forEach(function (c) { c.addEventListener('click', function () {
      pm = c.dataset.pm; $$('#sheet [data-pm]').forEach(function (x) { x.setAttribute('aria-pressed', x === c); });
      var m = ms.filter(function (x) { return x.method === pm; })[0]; $('#wto').textContent = m ? m.to : '';
    }); });
    $('#wqr').addEventListener('change', function () {
      var inp = this; if (!inp.files[0]) return;
      var fd = new FormData(); fd.append('file', inp.files[0]); toast(t('loading'));
      api('payout_qr', fd, true).then(function (r) {
        if (!r.ok) { toast(r.error || t('net'), true); return; }
        toast('✓ ' + t('qrHave')); S.wallet.payoutMethods = (r.data && r.data.payoutMethods) || S.wallet.payoutMethods; sheetWithdraw();
        var q = $('#sheet [data-pm="qr"]'); if (q) q.click();
      });
    });
    $('#wgo').addEventListener('click', function () {
      var b = this; if (!pm) { toast(t('addPayout'), true); return; }
      busy(b, true);
      api('withdraw', { amount: +$('#wa').value, note: $('#wn').value, method: pm }).then(function (r) { busy(b, false); if (!r.ok) { toast(r.error, true); return; } closeSheet(); toast('✓ ' + (r.message || t('sentOffice'))); load(); });
    });
  }
  /* bank2 (30 Nov 2026, owner: "Yes, merge them"): ONE pay-the-company system. The sheet shows the agent
     card's own pay ways (UPI QR with the AGT reference / the Nepal QR + "Remarks मा AGT…" / the company bank
     account) and files an agent_deposits row (AgentDeposits::create); the office confirms it on
     admin/agent-deposits.php. The old sheet below runs only with ap_deposit_legacy_on = 1.
     Review fixes: every word through t() (the page's ने / हि / EN switch); a Nepal member sees the cash owed
     as "≈ रू X" too (cash × rate, oweLocal from the API) and the amount is prefilled with it, as the agent
     card does - their report is filed in रू. */
  function npr(n) { n = +n || 0; return 'रू ' + n.toLocaleString('en-IN', { maximumFractionDigits: 2 }); }
  function sheetPayMerged(pi) {
    var cur = pi.currency === 'NPR' ? 'NPR' : 'INR', sym = cur === 'NPR' ? 'रू' : '₹';
    var owe = pi.owed && pi.owed.cash > 0 ? pi.owed.cash : 0;
    var oweLocal = owe > 0 ? (+pi.oweLocal > 0 ? +pi.oweLocal : (cur === 'INR' ? owe : 0)) : 0;
    if (!pi.may) { sheet('<h2>' + esc(t('payIn')) + '</h2><div class="ap-note warn">' + esc(t('pmClosed')) + '</div>'); return; }
    sheet('<h2>' + esc(t('payIn')) + '</h2>'
      + '<p class="lead">' + esc(t('pmLead')) + '</p>'
      + (owe > 0 ? '<p class="ap-hint">' + esc(t('holding')) + ': <b>' + money(owe) + '</b>' + (cur === 'NPR' && oweLocal > 0 ? ' <b>≈ ' + esc(npr(oweLocal)) + '</b>' : '') + '</p>' : '')
      + '<p class="ap-hint">' + esc(t('pmRef')) + ': <b class="ap-mono">' + esc(pi.ref) + '</b></p>'
      + '<label class="ap-field"><span>' + esc(t('amount')) + ' (' + sym + ')</span><input class="ap-in" id="pa" type="number" inputmode="decimal" min="1" step="0.01" value="' + (oweLocal > 0 ? oweLocal : '') + '"></label>'
      + '<div id="payWays" style="text-align:center"></div>'
      + '<label class="ap-field"><span>' + esc(t('pmUtr')) + '</span><input class="ap-in ap-mono" id="pu" maxlength="40" autocomplete="off" required></label>'
      + '<label class="ap-field"><span>' + esc(t('pmPaidOn')) + '</span><input class="ap-in" id="pd" type="date" value="' + esc(pi.today || '') + '" max="' + esc(pi.today || '') + '"></label>'
      + '<label class="ap-field"><span>' + esc(t('proof')) + '</span><input class="ap-in" id="pf" type="file" accept="image/*"></label>'
      + '<label class="ap-field"><span>' + esc(t('note')) + '</span><input class="ap-in" id="pn" maxlength="200"></label>'
      + '<button type="button" class="ap-btn wa block" id="pgo">' + esc(t('pmSend')) + '</button>');
    var ways = function () {
      var a = +$('#pa').value || 0;
      api('pay_ways', { amount: a }).then(function (r) {
        var box = $('#payWays'); if (!box) return;
        if (!r.ok) { box.innerHTML = '<div class="ap-note">' + esc(r.error || t('net')) + '</div>'; return; }
        var d = r.data || {}, h = '';
        if (d.upi) {
          h += (d.upi.qr ? '<img alt="UPI QR" src="' + esc(d.upi.qr) + '" style="max-width:240px;width:100%;margin:0 auto 10px;border-radius:16px;box-shadow:var(--sh-2)">' : '')
            + (a > 0 ? '<a class="ap-btn gold block" href="' + esc(d.upi.uri) + '">₹ ' + esc(t('payUpi')) + '</a>' : '')
            + '<p class="ap-hint" style="overflow-wrap:anywhere">UPI: <span class="ap-mono">' + esc(d.upi.id) + '</span> · ' + esc(t('pmNote')) + ': <b class="ap-mono">' + esc(d.ref) + '</b></p>';
        }
        if (d.np) {
          h += (d.np.qr ? '<img alt="Nepal QR" src="' + esc(d.np.qr) + '" style="max-width:240px;width:100%;margin:0 auto 10px;border-radius:16px;box-shadow:var(--sh-2)">' : '')
            + '<p class="ap-hint" style="overflow-wrap:anywhere">' + esc(d.np.kind) + (d.np.payee ? ': <span class="ap-mono">' + esc(d.np.payee) + '</span>' : '') + '</p>'
            + '<div class="ap-note warn">' + esc(d.np.note) + (a > 0 ? ' · ' + esc(npr(a)) : '') + '</div>';
        }
        if (d.bank && d.bank.length) {
          h += '<div class="ap-note" style="text-align:left;margin-top:8px"><b>' + esc(t('pmBank')) + '</b>'
            + d.bank.map(function (x) { return '<div style="overflow-wrap:anywhere">' + esc(x[0]) + ': <span class="ap-mono">' + esc(x[1]) + '</span></div>'; }).join('')
            + '<div>' + esc(t('pmRemarks')) + ': <b class="ap-mono">' + esc(d.ref) + '</b></div></div>';
        }
        if (!h) h = '<div class="ap-note">' + esc(t('pmNoWay')) + '</div>';
        box.innerHTML = h;
      });
    };
    $('#pa').addEventListener('change', ways); ways();
    $('#pgo').addEventListener('click', function () {
      var b = this, fd = new FormData();
      if ($('#pu').value.replace(/[^A-Za-z0-9]/g, '').length < 6) { toast(t('pmNeedUtr'), true); $('#pu').focus(); return; }
      fd.append('amount', $('#pa').value); fd.append('utr', $('#pu').value); fd.append('paid_on', $('#pd').value); fd.append('note', $('#pn').value);
      if ($('#pf').files[0]) fd.append('proof', $('#pf').files[0]);
      busy(b, true);
      api('deposit', fd, true).then(function (r) { busy(b, false); if (!r.ok) { toast(r.error, true); return; } closeSheet(); toast(r.message || ('✓ ' + t('sentOffice'))); load(); });
    });
  }
  function sheetPay() {
    if (S.wallet && S.wallet.payIn && S.wallet.payIn.merged) { sheetPayMerged(S.wallet.payIn); return; }
    var cash = S.wallet.balances.cash;
    sheet('<h2>' + esc(t('payIn')) + '</h2><p class="lead">' + esc(t('payLead')) + '</p>'
      + '<label class="ap-field"><span>' + esc(t('amount')) + '</span><input class="ap-in" id="pa" type="number" inputmode="decimal" min="1" value="' + (cash > 0 ? cash : '') + '"></label>'
      + '<div id="payQr" style="text-align:center"></div>'
      + '<div class="ap-field"><span>' + esc(t('purpose')) + '</span><div class="ap-chips"><button type="button" class="ap-chip" data-pp="handover" aria-pressed="true">' + esc(t('handover')) + '</button><button type="button" class="ap-chip" data-pp="security" aria-pressed="false">' + esc(t('security')) + '</button></div></div>'
      + '<div class="ap-field"><span>' + esc(t('method')) + '</span><div class="ap-chips">' + ['upi', 'bank', 'cash', 'esewa'].map(function (x, i) { return '<button type="button" class="ap-chip" data-pm="' + x + '" aria-pressed="' + (i === 0) + '">' + x.toUpperCase() + '</button>'; }).join('') + '</div></div>'
      + '<label class="ap-field"><span>' + esc(t('utr')) + '</span><input class="ap-in ap-mono" id="pu" maxlength="40" autocomplete="off"></label>'
      + '<label class="ap-field"><span>' + esc(t('proof')) + '</span><input class="ap-in" id="pf" type="file" accept="image/*,application/pdf"></label>'
      + '<button type="button" class="ap-btn wa block" id="pgo">' + esc(t('send')) + '</button>');
    var pp = 'handover', pm = 'upi';
    $$('#sheet [data-pp]').forEach(function (c) { c.addEventListener('click', function () { pp = c.dataset.pp; $$('#sheet [data-pp]').forEach(function (x) { x.setAttribute('aria-pressed', x === c); }); }); });
    $$('#sheet [data-pm]').forEach(function (c) { c.addEventListener('click', function () { pm = c.dataset.pm; $$('#sheet [data-pm]').forEach(function (x) { x.setAttribute('aria-pressed', x === c); }); }); });
    var showQr = function () {
      var a = +$('#pa').value; if (!(a > 0)) { $('#payQr').innerHTML = ''; return; }
      api('pay_link', { amount: a }).then(function (r) {
        if (!r.ok) { $('#payQr').innerHTML = '<div class="ap-note">' + esc(r.error) + '</div>'; return; }
        $('#payQr').innerHTML = '<img alt="UPI QR" src="' + esc(r.data.qr) + '" style="max-width:240px;margin:0 auto 10px;border-radius:16px;box-shadow:var(--sh-2)">'
          + '<a class="ap-btn gold block" href="' + esc(r.data.upi) + '">₹ ' + esc(t('payUpi')) + '</a><p class="ap-hint">UPI: <span class="ap-mono">' + esc(r.data.to) + '</span></p>';
      });
    };
    $('#pa').addEventListener('change', showQr); showQr();
    $('#pgo').addEventListener('click', function () {
      var b = this, fd = new FormData();
      fd.append('amount', $('#pa').value); fd.append('purpose', pp); fd.append('method', pm); fd.append('utr', $('#pu').value);
      if ($('#pf').files[0]) fd.append('proof', $('#pf').files[0]);
      busy(b, true);
      api('deposit', fd, true).then(function (r) { busy(b, false); if (!r.ok) { toast(r.error, true); return; } closeSheet(); toast('✓ ' + t('sentOffice')); load(); });
    });
  }
  function sheetStatement() {
    var d = new Date(), from = new Date(d.getFullYear(), d.getMonth(), 1);
    var iso = function (x) { return x.toISOString().slice(0, 10); };
    sheet('<h2>' + esc(t('statement')) + '</h2><div class="ap-grid2"><label class="ap-field"><span>' + esc(t('from')) + '</span><input class="ap-in" id="sf" type="date" value="' + iso(from) + '"></label>'
      + '<label class="ap-field"><span>' + esc(t('to')) + '</span><input class="ap-in" id="st" type="date" value="' + iso(d) + '"></label></div>'
      + '<button type="button" class="ap-btn block" id="sgo">📄 ' + esc(t('getPdf')) + '</button>');
    $('#sgo').addEventListener('click', function () {
      var b = this; busy(b, true);
      api('statement', { from: $('#sf').value, to: $('#st').value }).then(function (r) { busy(b, false); if (!r.ok) { toast(r.error, true); return; } closeSheet(); window.open(r.data.url, '_blank'); });
    });
  }

  /* ---- Documents ---- */
  function tabDocs() {
    var m = S.me.member;
    var doc = function (slot, label, has) {
      return '<li><span class="ic q ' + (has ? 'green' : 'gold') + '">' + (has ? '✓' : '＋') + '</span><span class="t"><b>' + esc(label) + '</b><small>' + esc(has ? m.idType + ' ' + (m.idMasked || '') : t('none')) + '</small></span>'
        + (has ? '<a class="ap-btn ghost sm" href="/me/doc.php?k=kyc' + slot + '" target="_blank" rel="noopener">' + esc(t('open')) + '</a>' : '')
        + '<label class="ap-btn ghost sm" style="position:relative;margin-left:6px">' + esc(has ? t('replace') : t('addFile')) + '<input type="file" accept="image/*,application/pdf" data-kyc="' + slot + '" style="position:absolute;inset:0;opacity:0"></label></li>';
    };
    return '<section class="ap-card"><div class="ap-row" style="justify-content:space-between"><h2>' + esc(t('docs')) + '</h2><span class="ap-status ' + (m.kycStatus === 'verified' ? 'valid' : (m.kycStatus === 'rejected' ? 'revoked' : 'expired')) + '">' + esc(t('kyc')) + ': ' + esc(m.kycStatus) + '</span></div>'
      + '<ul class="ap-pass">' + doc(1, t('docFront'), m.hasDoc1) + doc(2, t('docBack'), m.hasDoc2) + '</ul>' + myFormBtn() + '</section>'
      /* 31 Oct 2026 (owner: "documents haru pani herne, upload garne option chhaina"): every file of
         theirs (form photos, signature, paper pages, extras) — open any, add more (me/doc.php) */
      + '<section class="ap-card"><h2>' + esc(t('allDocs')) + '</h2><ul class="ap-pass" id="docList"><li><span class="t"><small>' + esc(t('loading')) + '</small></span></li></ul>'
      + '<form id="docAdd" style="margin-top:12px"><label class="ap-field"><span>' + esc(t('docKind')) + '</span><select class="ap-in" name="label" id="docLabel"></select></label>'
      + '<div class="ap-actions"><label class="ap-btn sm" style="position:relative">🖼 ' + esc(t('pickFile')) + '<input type="file" name="file" accept="image/*,application/pdf" style="position:absolute;inset:0;opacity:0"></label>'
      + '<label class="ap-btn ghost sm" style="position:relative">📸 ' + esc(t('camera')) + '<input type="file" name="file" accept="image/*" capture="environment" style="position:absolute;inset:0;opacity:0"></label></div>'
      + '<p class="ap-hint">' + esc(t('docAddLead')) + '</p></form></section>';
  }
  function docsBind() {
    var list = $('#docList'), form = $('#docAdd');
    if (!list || !form) return;
    var paint = function (docs) {
      list.innerHTML = docs.length ? docs.map(function (d) {
        return '<li><span class="ic q green">✓</span><span class="t"><b>' + esc(d.label) + '</b></span><a class="ap-btn ghost sm" href="/me/doc.php?k=' + encodeURIComponent(d.key) + '" target="_blank" rel="noopener">' + esc(t('open')) + '</a></li>';
      }).join('') : '<li><span class="t"><small>' + esc(t('none')) + '</small></span></li>';
    };
    fetch('/me/doc.php?list=1', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j || !j.ok) { paint([]); return; }
      paint(j.docs || []);
      $('#docLabel').innerHTML = (j.labels || []).map(function (l) { return '<option>' + esc(l) + '</option>'; }).join('');
    }).catch(function () { paint([]); });
    $$('input[type=file]', form).forEach(function (inp) { inp.addEventListener('change', function () {
      if (!inp.files[0]) return;
      var fd = new FormData(); fd.append('file', inp.files[0]); fd.append('label', $('#docLabel').value || '');
      toast(t('loading'));
      fetch('/me/doc.php', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': C.csrf, Accept: 'application/json' }, body: fd })
        .then(function (r) { return r.json(); }).then(function (j) {
          inp.value = '';
          if (j && j.ok) { toast('✓ ' + (j.message || t('saved'))); paint((j.data && j.data.docs) || j.docs || []); }
          else toast((j && (j.error || j.message)) || t('net'), true);
        }).catch(function () { toast(t('net'), true); });
    }); });
  }

  /* ---- Profile ---- */
  function tabMe() {
    var m = S.me.member, bk = m.bank;
    var pk = (S.me.passkeys || []).map(function (p) { return '<li><span class="ic q violet">🔐</span><span class="t"><b>' + esc(p.label || 'Passkey') + '</b><small>' + esc(fmtDate(p.created_at)) + '</small></span><button type="button" class="ap-btn danger sm" data-pk="' + p.id + '">' + esc(t('remove')) + '</button></li>'; }).join('');
    var wa = (S.me.whatsapp || []).map(function (w) { return '<li><span class="ic q green">💬</span><span class="t"><b class="ap-mono">+' + esc(w.phone) + '</b><small>' + esc(fmtDate(w.verified_at)) + '</small></span></li>'; }).join('');
    var bloods = ['', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'].map(function (b) { return '<option' + (m.bloodGroup === b ? ' selected' : '') + '>' + b + '</option>'; }).join('');
    return '<section class="ap-card"><h3>' + esc(t('photo')) + '</h3><div class="ap-row" style="gap:16px"><div style="width:96px;height:116px;border-radius:14px;overflow:hidden;border:2px solid var(--gold);background:var(--soft);flex:0 0 auto">'
      + (m.photoUrl ? '<img alt="" src="' + esc(m.photoUrl) + '" style="width:100%;height:100%;object-fit:cover">' : '') + '</div>'
      /* 31 Oct 2026 (owner: "photo khichne matra option chha, upload garne option chhaina"): camera OR a photo from the gallery */
      + '<div><p class="lead" style="margin:0 0 10px">' + esc(t('photoLead')) + '</p><div class="ap-actions" style="margin:0">'
      + '<label class="ap-btn sm" style="position:relative">📸 ' + esc(t('camera')) + '<input type="file" accept="image/*" capture="user" class="newPhoto" style="position:absolute;inset:0;opacity:0"></label>'
      + '<label class="ap-btn ghost sm" style="position:relative">🖼 ' + esc(t('pickFile')) + '<input type="file" accept="image/*" class="newPhoto" style="position:absolute;inset:0;opacity:0"></label></div></div></div></section>'
      + '<section class="ap-card"><h3>' + esc(t('details')) + '</h3><dl class="ap-review"><dt>ID</dt><dd class="ap-mono">' + esc(m.idNo || '—') + '</dd><dt>' + esc(t('mobile')) + '</dt><dd>' + esc(m.callDisplay || m.phone) + '</dd><dt>Branch</dt><dd>' + esc(m.branch || '—') + '</dd></dl>'
      + '<form id="pForm" style="margin-top:14px"><div class="ap-grid2"><label class="ap-field"><span>' + esc(t('dob')) + '</span><input class="ap-in" type="date" name="dob" value="' + esc(m.dob) + '"></label>'
      + '<label class="ap-field"><span>' + esc(t('blood')) + '</span><select class="ap-sel" name="blood_group">' + bloods + '</select></label></div>'
      + '<div class="ap-grid2"><label class="ap-field"><span>' + esc(t('emergency')) + ' · ' + esc(t('emName')) + '</span><input class="ap-in" name="emergency_name" value="' + esc(m.emergencyName) + '"></label>'
      + '<label class="ap-field"><span>' + esc(t('emPhone')) + '</span><input class="ap-in" type="tel" name="emergency_phone" value="' + esc(m.emergencyPhone) + '"></label></div>'
      + '<button type="submit" class="ap-btn block">' + esc(t('save')) + '</button></form></section>'
      + '<section class="ap-card"><h3>' + esc(t('bank')) + '</h3><form id="bForm"><label class="ap-field"><span>' + esc(t('upi')) + '</span><input class="ap-in" name="upi_id" value="' + esc(bk.upi) + '" placeholder="name@okaxis"></label>'
      + '<div class="ap-grid2"><label class="ap-field"><span>' + esc(t('holder')) + '</span><input class="ap-in" name="bank_holder" value="' + esc(bk.holder) + '"></label>'
      + '<label class="ap-field"><span>' + esc(t('account')) + '</span><input class="ap-in" name="bank_account" inputmode="numeric" placeholder="' + (bk.last4 ? '••••' + esc(bk.last4) : '') + '"></label></div>'
      + '<div class="ap-grid2"><label class="ap-field"><span>' + esc(t('ifsc')) + '</span><input class="ap-in" name="bank_ifsc" value="' + esc(bk.ifsc) + '"></label>'
      + '<label class="ap-field"><span>' + esc(t('esewa')) + '</span><input class="ap-in" name="esewa_id" value="' + esc(bk.esewa) + '"></label></div>'
      + '<label class="ap-field"><span>' + esc(t('branch')) + '</span><input class="ap-in" name="bank_branch" maxlength="120" value="' + esc(bk.branch) + '"></label>'
      + '<button type="submit" class="ap-btn block">' + esc(t('save')) + '</button></form>'
      /* 19 Nov 2026 (AG-2): the member's own bank / UPI QR (private — only the office sees it) */
      + '<div class="ap-row" style="gap:8px;flex-wrap:wrap;margin-top:12px">'
      + (m.payoutQr ? '<a class="ap-btn ghost sm" href="' + esc(C.api) + '?a=payout_qr" target="_blank" rel="noopener">✓ ' + esc(t('qrSee')) + '</a>' : '')
      + '<label class="ap-btn ghost sm" style="position:relative">🖼 ' + esc(t('qrUp')) + '<input type="file" accept="image/*" class="qrUp" style="position:absolute;inset:0;opacity:0"></label></div>'
      + '<p class="ap-hint" style="margin:8px 0 0">' + (m.payoutVerified ? '✅ ' + esc(t('verified')) : '• ' + esc(t('notVerified'))) + '</p></section>'
      + '<section class="ap-card"><h3>' + esc(t('security_t')) + '</h3><p class="lead">' + esc(t('fpLead')) + '</p><ul class="ap-pass">' + pk + '</ul>'
      + (window.PublicKeyCredential ? '<button type="button" class="ap-btn block" id="fpAdd" style="margin-top:10px">🔐 ' + esc(t('fpOn')) + '</button>' : '')
      + '<h3 style="margin-top:18px">' + esc(t('waLinked')) + '</h3><ul class="ap-pass">' + (wa || '<li><span class="t"><small>' + esc(t('none')) + '</small></span></li>') + '</ul>'
      + '<p class="ap-hint">' + esc(t('waHow')) + ' <b class="ap-mono">' + esc(m.idNo || '') + '</b></p></section>'
      + '<section class="ap-card">' + (C.admin ? '<a class="ap-btn ghost block" href="' + esc(C.admin) + '" style="margin-bottom:10px">' + (C.adminLabel ? esc(C.adminLabel) : '🏢 ' + esc(t('adminPanel'))) + '</a>' : '')
      + '<button type="button" class="ap-btn danger block" id="out">' + esc(t('signOut')) + '</button><p class="ap-hint" style="text-align:center;margin-top:12px">' + esc(t('office')) + ': ' + esc(C.office) + '</p></section>';
  }

  /* ---- events ---- */
  function bindTab() {
    var f = $('#flip'); if (f) { var flip = function () { f.classList.toggle('back'); }; f.addEventListener('click', flip); f.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); flip(); } }); }
    $$('[data-copy]').forEach(function (b) { b.addEventListener('click', function () { copy(b.dataset.copy); }); });
    $$('[data-go]').forEach(function (b) { b.addEventListener('click', function () { S.tab = b.dataset.go; history.replaceState(null, '', '#' + S.tab); renderTabs(); render(); }); });
    $$('[data-sheet]').forEach(function (b) { b.addEventListener('click', function () { ({ withdraw: sheetWithdraw, pay: sheetPay, statement: sheetStatement })[b.dataset.sheet](); }); });
    var vf = $('#vcForm');
    if (vf) {
      var theme = S.me.member.theme;
      $$('#themes [data-theme]').forEach(function (c) { c.addEventListener('click', function () { theme = c.dataset.theme; $$('#themes [data-theme]').forEach(function (x) { x.setAttribute('aria-pressed', x === c); }); }); });
      vf.addEventListener('submit', function (e) {
        e.preventDefault(); var b = $('button[type=submit]', vf), o = formObj(vf); o.vc_theme = theme; busy(b, true);
        api('profile_save', o).then(function (r) { busy(b, false); if (!r.ok) { toast(r.error, true); return; } toast('✓ ' + t('saved')); load(); });
      });
      $('#shareVc').addEventListener('click', shareCard);
    }
    var pf = $('#pForm'); if (pf) pf.addEventListener('submit', function (e) { e.preventDefault(); var b = $('button[type=submit]', pf); busy(b, true); api('profile_save', formObj(pf)).then(function (r) { busy(b, false); r.ok ? (toast('✓ ' + t('saved')), load()) : toast(r.error, true); }); });
    var bf = $('#bForm'); if (bf) bf.addEventListener('submit', function (e) { e.preventDefault(); var b = $('button[type=submit]', bf), o = formObj(bf); if (!o.bank_account) delete o.bank_account; busy(b, true); api('bank_save', o).then(function (r) { busy(b, false); r.ok ? (toast('✓ ' + (r.message || t('saved'))), load()) : toast(r.error, true); }); });
    $$('.newPhoto').forEach(function (np) { np.addEventListener('change', function () {
      if (!np.files[0]) return; var fd = new FormData(); fd.append('file', np.files[0]);
      toast(t('loading')); api('photo', fd, true).then(function (r) { r.ok ? (toast('✓ ' + (r.message || t('saved'))), load()) : toast(r.error, true); });
    }); });
    docsBind();
    var sj = $('#shareJoin'); if (sj) sj.addEventListener('click', shareJoin);
    var sb2 = $('#shareBook'); if (sb2) sb2.addEventListener('click', shareBook);
    $$('.qrUp').forEach(function (inp) { inp.addEventListener('change', function () {
      if (!inp.files[0]) return; var fd = new FormData(); fd.append('file', inp.files[0]);
      toast(t('loading')); api('payout_qr', fd, true).then(function (r) { r.ok ? (toast('✓ ' + t('qrHave')), load()) : toast(r.error || t('net'), true); });
    }); });
    $$('[data-kyc]').forEach(function (inp) { inp.addEventListener('change', function () {
      if (!inp.files[0]) return; var fd = new FormData(); fd.append('file', inp.files[0]); fd.append('slot', inp.dataset.kyc);
      api('kyc_upload', fd, true).then(function (r) { r.ok ? (toast('✓ ' + (r.message || t('saved'))), load()) : toast(r.error, true); });
    }); });
    var fa = $('#fpAdd'); if (fa) fa.addEventListener('click', function () { passkeyAdd(fa); });
    $$('[data-bus]').forEach(function (b) { b.addEventListener('click', sheetBus); });
    $$('[data-pk]').forEach(function (b) { b.addEventListener('click', function () { api('pk_delete', { id: +b.dataset.pk }).then(function () { load(); }); }); });
    var out = $('#out'); if (out) out.addEventListener('click', function () { api('logout', {}).then(function () { C.signed = false; S.me = null; S.tab = 'id'; history.replaceState(null, '', location.pathname); renderLogin(); }); });
  }
  /* ---- 🚌 Start bus location: explain the permission, then open the driver app signed in ---- */
  function sheetBus() {
    var why = t('busWhy'); if (!Array.isArray(why)) why = W.en.busWhy;
    sheet('<h2>🚌 ' + esc(t('busT')) + '</h2><ul class="ap-pass">' + why.map(function (w, i) {
      return '<li><span class="ic q ' + (['blue', 'green', 'gold', 'violet'][i] || 'blue') + '">' + (['📍', '✅', '🔌', '🔒'][i] || '•') + '</span><span class="t"><b style="font-weight:600">' + esc(w) + '</b></span></li>';
    }).join('') + '</ul><button type="button" class="ap-btn gold block" id="busGo" style="min-height:60px;font-size:18px;margin-top:12px">📍 ' + esc(t('busGo')) + '</button>');
    $('#busGo').addEventListener('click', function () {
      var b = this, prev = '';
      try { prev = localStorage.getItem('shgDrv:token') || ''; } catch (e) {}
      busy(b, true);
      api('bus_link', { prev: prev }).then(function (r) {
        busy(b, false);
        if (!r.ok) { toast(r.error || t('net'), true); return; }
        var tok = r.data.token, kept = false;
        try {
          localStorage.setItem('shgDrv:token', tok); localStorage.setItem('shgDrv:name', r.data.name || '');
          localStorage.setItem('shgDrv:role', r.data.role || 'driver');
          kept = localStorage.getItem('shgDrv:token') === tok;
        } catch (e) { kept = false; }
        // Same site: the driver app reads the sign-in from storage. If this browser refuses storage,
        // hand it over once in the #fragment (not sent to the server; the app wipes it at once).
        location.href = r.data.app + (kept ? '' : '#t=' + tok);
      });
    });
  }
  function formObj(f) { var o = {}; $$('[name]', f).forEach(function (el) { o[el.name] = el.value; }); return o; }
  function copy(text) {
    (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject()).then(function () { toast('✓ ' + t('copied')); }, function () { prompt('', text); });
  }
  function shareCard() {
    var m = S.me.member, url = S.me.share;
    var text = m.name + ' — ' + m.designation + ' · ' + (m.idNo || '') + '\nWA: ' + m.waDisplay + '\n' + url;
    fetch(S.me.cards['vc-front'], { credentials: 'same-origin' }).then(function (r) { return r.blob(); }).then(function (blob) {
      var file = new File([blob], 'visiting-card.png', { type: 'image/png' });
      if (navigator.canShare && navigator.canShare({ files: [file] })) return navigator.share({ files: [file], text: text });
      window.open('https://wa.me/?text=' + encodeURIComponent(text), '_blank');
    }).catch(function () { window.open('https://wa.me/?text=' + encodeURIComponent(text), '_blank'); });
  }

  setLang();
  if (!C.ready) { $('#app').innerHTML = '<section class="ap-card"><div class="ap-note warn">Agent Pro is not installed yet.</div></section>'; return; }
  C.signed ? start() : renderLogin();
})();
