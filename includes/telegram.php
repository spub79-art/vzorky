<?php
// Načtení konfigurace
include_once(__DIR__ . '/../config/config.php');

/**
 * Escape pro Telegram HTML parse_mode (jen & < >).
 */
function telegram_escape($text) {
    return htmlspecialchars((string)$text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Zápis do logs/telegram.log (best-effort).
 */
function telegram_log($msg) {
    $line = date('Y-m-d H:i:s') . ' ' . $msg . PHP_EOL;
    $dir = dirname(__DIR__) . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    @file_put_contents($dir . '/telegram.log', $line, FILE_APPEND | LOCK_EX);
}

/**
 * HTTP POST na Telegram API (curl, jinak file_get_contents).
 * @return array{ok:bool, body:?string, error:?string}
 */
function telegram_http_post($url, array $data) {
    $payload = http_build_query($data);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $errno) {
            return ['ok' => false, 'body' => null, 'error' => 'curl: ' . ($err ?: ('errno ' . $errno))];
        }
        if ($code >= 400) {
            return ['ok' => false, 'body' => $body, 'error' => 'HTTP ' . $code];
        }
        return ['ok' => true, 'body' => $body, 'error' => null];
    }

    $options = [
        'http' => [
            'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
            'method'  => 'POST',
            'content' => $payload,
            'timeout' => 12,
            'ignore_errors' => true,
        ]
    ];
    $context = stream_context_create($options);
    $body = @file_get_contents($url, false, $context);
    if ($body === false) {
        return ['ok' => false, 'body' => null, 'error' => 'file_get_contents failed'];
    }
    return ['ok' => true, 'body' => $body, 'error' => null];
}

/**
 * Odeslání zprávy do Telegramu
 * @param string $message Text zprávy
 * @param string $channel Klíč kanálu ('dev', 'vyvoj', 'nakup', 'kvalita')
 */
function sendTelegram($message, $channel = 'dev') {

    // ========================================================
    // 🛑 AUTOMATICKÝ PŘEPÍNAČ PROSTŘEDÍ 🛑
    // ========================================================
    $orig_channel = (string)$channel;
    $is_test_mode = defined('IS_DEV') ? IS_DEV : true;

    if ($is_test_mode && $channel !== 'dev') {
        $message = "🛠 <b>[TEST -> " . strtoupper($channel) . "]</b>\n" . $message;
        $channel = 'dev'; // Přesměrování na tvé ID
    }

    $botToken = defined('TG_BOT_TOKEN') ? TG_BOT_TOKEN : "";

    // Mapování klíčů na konstanty z configu
    $chats = [
        'dev'     => defined('TG_CHAT_DEV') ? TG_CHAT_DEV : "",
        'vyvoj'   => defined('TG_CHAT_VYVOJ') ? TG_CHAT_VYVOJ : "",
        'nakup'   => defined('TG_CHAT_NAKUP') ? TG_CHAT_NAKUP : "",
        'kvalita' => defined('TG_CHAT_KVALITA') ? TG_CHAT_KVALITA : ""
    ];

    $ch_label = $orig_channel . '->' . $channel;

    // Kontrola, jestli kanál existuje a má vyplněné ID
    if ($botToken === '' || !isset($chats[$channel]) || $chats[$channel] === '' || $chats[$channel] === null) {
        telegram_log('SKIP channel=' . $ch_label . ' (chybi token nebo chat_id)');
        return false;
    }

    $url = "https://api.telegram.org/bot" . $botToken . "/sendMessage";

    $data = [
        'chat_id' => $chats[$channel],
        'text' => $message,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => false
    ];

    $res = telegram_http_post($url, $data);
    if ($res['ok'] && $res['body']) {
        $json = json_decode($res['body'], true);
        if (!empty($json['ok'])) {
            return true;
        }
        // Častá chyba: nevalidní HTML v parse_mode → zkusit plain text
        $desc = $json['description'] ?? 'unknown';
        telegram_log('FAIL HTML channel=' . $ch_label . ': ' . $desc);
        unset($data['parse_mode']);
        $data['text'] = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</b>', '</a>'], ["\n", "\n", "\n", '', ''], $message));
        $data['text'] = html_entity_decode($data['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $res2 = telegram_http_post($url, $data);
        if ($res2['ok'] && $res2['body']) {
            $json2 = json_decode($res2['body'], true);
            if (!empty($json2['ok'])) {
                telegram_log('OK plain fallback channel=' . $ch_label);
                return true;
            }
            telegram_log('FAIL plain channel=' . $ch_label . ': ' . ($json2['description'] ?? 'unknown'));
        } else {
            telegram_log('FAIL plain channel=' . $ch_label . ': ' . ($res2['error'] ?? 'no body'));
        }
        return false;
    }

    telegram_log('FAIL http channel=' . $ch_label . ': ' . ($res['error'] ?? 'no body') . (!empty($res['body']) ? (' | ' . substr($res['body'], 0, 200)) : ''));
    return false;
}
?>
