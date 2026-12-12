<?php
/**
 * =====================================================================
 *  POST /api/chatbot.php — SHG सहायक number menu for the website chat
 *  (cb1, 12 Dec 2026). The engine is includes/chatmenu.php (shared with
 *  WhatsApp); this file only checks the door.
 *
 *  Body:  { sid: 32-64 hex/[-_] chars (the browser's own chat id),
 *           input: "" | "__open" | "__lang" | "1".."99" | short text,
 *           lang?: ne|hi|en|gu }
 *  Reply: { ok:true, data:{ state, lang, msgs:[{text, buttons[{n,label}],
 *           calls[{label,tel,show}], links[{label,url}|{label,fill}], input?, home? }],
 *           miss, act } }
 *    miss = the text was not a menu answer -> the widget hands it to its
 *           normal assistant (api/ai-chat.php) exactly as before.
 *    act  = {type:'fill', text} -> the widget opens the booking card filled in.
 *
 *  No AI, no key, no cost. Rate limit 60 / minute and 1500 / day per IP.
 * =====================================================================
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/chatmenu.php';
require_once INCLUDE_PATH . '/aitools.php';

try {
    Security::requirePost();
    Security::requireCsrf();
    Security::requireRateLimit('chatbot_menu', Security::clientIp(), 60, 60);
    Security::requireRateLimit('chatbot_menu_day', Security::clientIp(), 1500, 86400);

    if (!ChatMenu::webOn()) {
        Response::error('The menu assistant is switched off.', 503);
    }

    $sid = (string) Response::field('sid', '');
    if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $sid) !== 1) {
        Response::invalid(['sid' => 'Bad chat id.']);
    }
    $input = trim((string) Response::field('input', ''));
    $input = mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $input), 0, 160);
    $lang  = (string) Response::field('lang', '');
    $lang  = in_array($lang, ChatMenu::LANGS, true) ? $lang : '';

    $ctx = AiTools::whoIsWeb();
    // the browser id is prefixed with "w:" so it can never be a WhatsApp session ("wa:<number>")
    $out = ChatMenu::web($ctx, 'w:' . $sid, $input, $lang);
    $out['role'] = (string) ($ctx['role'] ?? 'customer');
    Response::success($out);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 400);
} catch (Throwable $e) {
    Response::serverError($e);
}
