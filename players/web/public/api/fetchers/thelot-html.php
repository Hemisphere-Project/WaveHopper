<?php
// The Lot Radio now-playing fetcher.
// Source: homepage HTML (React Flight payload) at https://www.thelotradio.com/
// The page embeds a `schedule` array (about four weeks around today) of event
// objects {id, summary, description, start, end, reccuring, …}. No dedicated
// now-playing JSON endpoint was found, and ffprobe did not expose a visible HLS
// ID3/data stream on the live variant.
//
// The array is located and decoded as JSON — never matched field-by-field: a
// regex that required `start` right after `summary` returned nothing (204) from
// the day The Lot added `description` between them (seen 2026-12-02).
//
// Mapping: event.summary -> title (show name / host string as published by The Lot)
//          subtitle      -> null (no separate secondary field in the embedded data)
//          event.start   -> starts
//          event.end     -> ends
//          next.summary  -> next.title
// Cache key: thelot-html (30 s — show-level)

declare(strict_types=1);

function wh_fetch_nowplaying_thelot_html_can_use_stale(?array $cached): bool {
    if (!is_array($cached)) return false;

    $ends = isset($cached['ends']) && is_string($cached['ends']) ? strtotime($cached['ends']) : false;
    if ($ends === false) return false;

    // If a refresh fails, keep the previous slot only while it is still on air,
    // plus a small grace window for clock skew / fetch timing. Don't pin an old
    // day's schedule forever.
    return time() <= ($ends + 300);
}

// The JSON value that opens at $text[$pos] ('[' or '{'), decoded; null if it
// does not close or does not parse. String-aware, so brackets inside a show's
// description cannot unbalance it.
function wh_fetch_nowplaying_thelot_html_json_at(string $text, int $pos): ?array {
    $len = strlen($text);
    $depth = 0;
    for ($i = $pos; $i < $len; $i++) {
        $i += strcspn($text, '"[]{}', $i);
        if ($i >= $len) break;
        $c = $text[$i];
        if ($c === '"') {
            // Skip the string: to the next quote not escaped by a backslash.
            for ($i++; $i < $len; $i++) {
                $i += strcspn($text, '"\\', $i);
                if ($i >= $len || $text[$i] === '"') break;
                $i++; // a backslash: skip the escaped character
            }
            continue;
        }
        if ($c === '[' || $c === '{') {
            $depth++;
            continue;
        }
        $depth--;
        if ($depth === 0) {
            $value = json_decode(substr($text, $pos, $i - $pos + 1), true);
            return is_array($value) ? $value : null;
        }
    }
    return null;
}

// The homepage's `schedule` array. Next.js App Router pages carry their data as
// JS string literals (`self.__next_f.push([1,"…"])`), so the JSON is escaped
// once more inside the HTML: decode each literal, then look for the array.
// The raw HTML is searched too, in case the data ever moves to plain JSON
// (`__NEXT_DATA__`, a JSON-LD block).
function wh_fetch_nowplaying_thelot_html_schedule(string $raw): ?array {
    $texts = [$raw];
    $marker = 'self.__next_f.push([1,';
    $len = strlen($raw);
    $offset = 0;
    while (($at = strpos($raw, $marker, $offset)) !== false) {
        $start = $at + strlen($marker);
        $offset = $start;
        if (($raw[$start] ?? '') !== '"') continue;
        for ($i = $start + 1; $i < $len; $i++) {
            $i += strcspn($raw, '"\\', $i);
            if ($i >= $len || $raw[$i] === '"') break;
            $i++;
        }
        if ($i >= $len) break;
        $decoded = json_decode(substr($raw, $start, $i - $start + 1));
        if (is_string($decoded)) $texts[] = $decoded;
        $offset = $i + 1;
    }

    foreach ($texts as $text) {
        $offset = 0;
        while (($at = strpos($text, '"schedule":[', $offset)) !== false) {
            $offset = $at + 1;
            $schedule = wh_fetch_nowplaying_thelot_html_json_at($text, $at + strlen('"schedule":'));
            if ($schedule) return $schedule;
        }
    }
    return null;
}

function wh_fetch_nowplaying_thelot_html_extract(string $url): ?array {
    $raw = null;
    $tryStream = static function(bool $verifyPeer) use ($url): ?string {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", [
                    'Accept: text/html,application/xhtml+xml',
                    'User-Agent: Waverz.net/1.0 (+https://waverz.net)',
                ]),
                'timeout' => 5,
                'follow_location' => 1,
                'max_redirects' => 3,
                'ignore_errors' => true,
            ],
            'https' => [
                'verify_peer' => $verifyPeer,
                'verify_peer_name' => $verifyPeer,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        if (!is_string($body)) return null;
        $status = 0;
        if (isset($http_response_header[0]) && preg_match('#HTTP/\S+\s+(\d+)#', $http_response_header[0], $m)) {
            $status = (int)$m[1];
        }
        return ($status >= 200 && $status < 300) ? $body : null;
    };

    $tryCurl = static function(bool $verifyPeer) use ($url): ?string {
        if (!function_exists('curl_init')) return null;
        $ch = curl_init($url);
        if ($ch === false) return null;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT_MS => 5000,
            CURLOPT_USERAGENT => 'Waverz.net/1.0 (+https://waverz.net)',
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml'],
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => $verifyPeer,
            CURLOPT_SSL_VERIFYHOST => $verifyPeer ? 2 : 0,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($body !== false && $code >= 200 && $code < 300 && is_string($body)) ? $body : null;
    };

    $raw = $tryStream(true)
        ?? $tryCurl(true)
        // Shared hosts sometimes ship stale CA bundles or disable the HTTPS
        // stream wrapper; fall back to relaxed verification for this public,
        // read-only schedule page rather than blanking the now-playing card.
        ?? $tryStream(false)
        ?? $tryCurl(false);
    if ($raw === null) return null;

    $schedule = wh_fetch_nowplaying_thelot_html_schedule($raw);
    if (!$schedule) return null;

    $events = [];
    foreach ($schedule as $item) {
        if (!is_array($item)) continue;
        $summary = $item['summary'] ?? null;
        $startRaw = $item['start'] ?? null;
        $endRaw = $item['end'] ?? null;
        if (!is_string($summary) || !is_string($startRaw) || !is_string($endRaw)) continue;
        $title = trim(html_entity_decode($summary, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($title === '') continue;

        $startTs = strtotime($startRaw);
        $endTs = strtotime($endRaw);
        if ($startTs === false || $endTs === false || $startTs >= $endTs) continue;

        $rowKey = $title . '|' . $startTs . '|' . $endTs;
        $events[$rowKey] = [
            'title' => $title,
            'start' => $startTs,
            'end' => $endTs,
        ];
    }
    if (!$events) return null;

    $events = array_values($events);
    usort($events, static function(array $a, array $b): int {
        return $a['start'] <=> $b['start'];
    });

    $now = time();
    $current = null;
    $next = null;
    foreach ($events as $index => $event) {
        if ($event['start'] <= $now && $now < $event['end']) {
            $current = $event;
            $next = $events[$index + 1] ?? null;
            break;
        }
    }
    if ($current === null) return null;

    $result = [
        'title' => $current['title'],
        'subtitle' => null,
        'starts' => gmdate('Y-m-d\TH:i:s\Z', $current['start']),
        'ends' => gmdate('Y-m-d\TH:i:s\Z', $current['end']),
    ];
    if (is_array($next) && !empty($next['title'])) {
        $result['next'] = [
            'title' => $next['title'],
            'starts' => gmdate('Y-m-d\TH:i:s\Z', $next['start']),
        ];
    }

    return $result;
}

function wh_fetch_nowplaying_thelot_html(string $id, array $cfg, array $station): ?array {
    $key = 'thelot-html';
    $age = wh_cache_age($key);
    $cached = wh_cache_read($key);
    if ($age !== null && $age < 30) {
        if ($cached !== null) return $cached;
    }

    try {
        $url = (string)($cfg['endpoint'] ?? 'https://www.thelotradio.com/');
        $fresh = wh_fetch_nowplaying_thelot_html_extract($url);
    } catch (\Throwable $e) {
        $fresh = null;
    }

    if (is_array($fresh)) {
        wh_cache_write($key, $fresh);
        return $fresh;
    }

    return wh_fetch_nowplaying_thelot_html_can_use_stale($cached) ? $cached : null;
}