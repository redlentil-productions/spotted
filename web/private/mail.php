<?php
declare(strict_types=1);

/*
 * Building and sending emails: plain text, or plain text plus an HTML version with the sighting's
 * snapshot embedded in the message itself (not loaded from the site), so it shows in every mail app,
 * loads nothing when the email is opened, and keeps working after the site deletes the image.
 *
 * Needs lib.php (config(), base_url(), h(), describe_rules() and friends). Kept in its own file, with
 * names lib.php doesn't use, so it can be tried on the server before the rest of a deploy.
 */

/** The longest side of the snapshot copy sent in alert emails. Keeps each email around 100 KB. */
const ALERT_IMAGE_WIDTH = 960;

/**
 * A smaller copy of a snapshot for emailing, as JPEG bytes. Returns the original bytes if the
 * server's PHP has no GD, or if the image is already small.
 */
function alert_image(string $path): string {
    $bytes = (string)@file_get_contents($path);
    if ($bytes === '' || !function_exists('imagecreatefromstring')) {
        return $bytes;
    }
    $src = @imagecreatefromstring($bytes);
    if (!$src) {
        return $bytes;
    }
    $w = imagesx($src);
    $h = imagesy($src);
    if ($w <= ALERT_IMAGE_WIDTH && strlen($bytes) <= 150000) {
        imagedestroy($src);
        return $bytes;
    }
    $nw = min($w, ALERT_IMAGE_WIDTH);
    $nh = (int)round($h * $nw / $w);
    $dst = imagecreatetruecolor($nw, $nh);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    ob_start();
    imagejpeg($dst, null, 72);
    $out = (string)ob_get_clean();
    imagedestroy($src);
    imagedestroy($dst);
    return $out !== '' ? $out : $bytes;
}

/**
 * The text and HTML versions of an alert email for one subscriber, and the link their
 * List-Unsubscribe header should use. $cid is the Content-ID of the embedded snapshot.
 *
 * @return array{text: string, html: string, unsubscribe: string}
 */
function alert_email(array $cam, string $slug, array $subscriber, string $imageUrl, string $cid): array {
    $base = base_url();
    $unsubAll = $base . '/unsubscribe.php?t=' . $subscriber['token'];
    $intro = "Spotted saw movement on the {$cam['name']} camera feed just now.";
    $wander = 'Animals move around a lot, so they may have wandered off by the time you look.';
    $site = sites()[$cam['site']] ?? null;
    $siteName = $site ? ($site['short_name'] ?? $site['name']) : '';

    if (rules_are_cams_only($subscriber['rules'])) {
        // Subscribed cam by cam: offer to drop just this one.
        $unsub = $unsubAll . '&cam=' . urlencode($slug);
        $footText = "Stop alerts for this camera feed: $unsub\n";
        $footHtml = '<a href="' . h($unsub) . '" style="color:#5d6b60">Stop alerts for this camera feed</a> · ';
    } else {
        // Subscribed to a filter: send them back to it to change it.
        $unsub = $unsubAll;
        $what = implode('; ', describe_rules($subscriber['rules']));
        $change = $base . '/?' . filter_query($subscriber['rules']) . '#signup';
        $footText = "You get these for: $what\nChange your alerts: $change\n";
        $footHtml = 'You get these for: ' . h($what) . '<br><a href="' . h($change) . '" style="color:#5d6b60">Change your alerts</a> · ';
    }

    $text = "$intro\n\nWatch live: {$cam['page']}\nSnapshot: $imageUrl\n\n$wander\n\n"
        . $footText . "Stop all alerts: $unsubAll\n";

    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        . '<title>' . h($cam['name']) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f6f1e7">'
        . '<div style="max-width:600px;margin:0 auto;padding:24px 16px;font-family:system-ui,-apple-system,\'Segoe UI\',Roboto,sans-serif;color:#1f2a22;line-height:1.5">'
        . '<p style="margin:0 0 4px;font-size:22px;font-weight:800">Spotted<span style="color:#c8541f">.</span></p>'
        . '<p style="margin:0 0 16px;font-size:16px">' . h($intro) . '</p>'
        . '<a href="' . h($cam['page']) . '"><img src="cid:' . h($cid) . '" width="568" alt="The snapshot from the '
        . h($cam['name']) . ' camera feed, with a box around each spot that moved" '
        . 'style="display:block;width:100%;max-width:568px;height:auto;border-radius:8px;border:0"></a>'
        . '<p style="margin:8px 0 20px;font-size:13px;color:#5d6b60">' . h($cam['name'] . ($siteName !== '' ? ' · ' . $siteName : ''))
        . '. Boxes mark what moved: sometimes an animal, sometimes a keeper or a shadow.</p>'
        . '<p style="margin:0 0 20px"><a href="' . h($cam['page']) . '" style="display:inline-block;padding:10px 20px;border-radius:6px;'
        . 'background:#c8541f;color:#ffffff;font-weight:600;text-decoration:none">Watch live</a></p>'
        . '<p style="margin:0 0 24px;font-size:15px">' . h($wander) . '</p>'
        . '<p style="margin:0;padding-top:12px;border-top:1px solid #e2d9c6;font-size:13px;color:#5d6b60">'
        . $footHtml . '<a href="' . h($unsubAll) . '" style="color:#5d6b60">Stop all alerts</a></p>'
        . '</div></body></html>';

    return ['text' => $text, 'html' => $html, 'unsubscribe' => $unsub];
}

/**
 * Sends an email: plain text alone, or with an HTML version and, optionally, one embedded JPEG that the
 * HTML refers to as cid:$image['cid']. $image is ['cid' => ..., 'bytes' => ..., 'name' => ...].
 */
function send_message(string $to, string $subject, string $text, ?string $html = null, ?array $image = null, array $extraHeaders = []): bool {
    $c = config();
    $headers = [
        'From' => $c['mail_from'],
        'Reply-To' => $c['mail_reply_to'] ?? $c['mail_from'],
        'MIME-Version' => '1.0',
        'X-Mailer' => 'Spotted/' . (defined('SPOTTED_VERSION') ? SPOTTED_VERSION : ''),
    ];
    if ($html === null) {
        $headers['Content-Type'] = 'text/plain; charset=UTF-8';
        $body = $text;
    } else {
        $alt = 'alt-' . bin2hex(random_bytes(8));
        $parts = "--$alt\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode($text) . "\r\n"
            . "--$alt\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode($html) . "\r\n"
            . "--$alt--\r\n";
        if ($image === null || ($image['bytes'] ?? '') === '') {
            $headers['Content-Type'] = "multipart/alternative; boundary=\"$alt\"";
            $body = $parts;
        } else {
            // multipart/related: the text and HTML versions, then the image the HTML shows.
            $rel = 'rel-' . bin2hex(random_bytes(8));
            $name = preg_replace('/[^A-Za-z0-9._-]/', '', (string)($image['name'] ?? 'snapshot.jpg')) ?: 'snapshot.jpg';
            $headers['Content-Type'] = "multipart/related; boundary=\"$rel\"; type=\"multipart/alternative\"";
            $body = "--$rel\r\n"
                . "Content-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n"
                . $parts . "\r\n"
                . "--$rel\r\n"
                . "Content-Type: image/jpeg; name=\"$name\"\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . "Content-ID: <{$image['cid']}>\r\n"
                . "Content-Disposition: inline; filename=\"$name\"\r\n\r\n"
                . chunk_split(base64_encode($image['bytes'])) . "\r\n"
                . "--$rel--\r\n";
        }
    }
    $headers = array_merge($headers, $extraHeaders);
    if (($c['mail_mode'] ?? 'mail') === 'log') {
        $head = '';
        foreach ($headers as $k => $v) {
            $head .= "$k: $v\n";
        }
        $line = "To: $to\nSubject: $subject\n$head\n$body\n----\n";
        return file_put_contents(__DIR__ . '/mail.log', $line, FILE_APPEND) !== false;
    }
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    return mail($to, $encodedSubject, $body, $headers);
}
