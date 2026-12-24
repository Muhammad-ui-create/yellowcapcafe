<?php
/*
 * Signs the website's own emails (DKIM), so Outlook can verify they really come from
 * yellowcapcafe.com. Used by notify.php. Opening this file directly does nothing.
 *
 * The private key is made on the server the first time it is needed and kept one level
 * ABOVE public_html, so it is never downloadable and never in Git. The matching public
 * key is saved next to it and goes in DNS as a TXT record at web1._domainkey.
 */

const SIGN_DOMAIN   = 'yellowcapcafe.com';
const SIGN_SELECTOR = 'web1';

function site_mail_key(string $dir): ?OpenSSLAsymmetricKey {
    $file = $dir . '/yellowcap-mail-key.pem';
    if (!is_file($file)) {
        $new = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (!$new || !openssl_pkey_export($new, $pem)) return null;
        $public = openssl_pkey_get_details($new)['key'];
        // 'x' fails if another request made the key a moment earlier: keep that one.
        $old = umask(0077);
        $fh = @fopen($file, 'x');
        umask($old);
        if ($fh) {
            fwrite($fh, $pem);
            fclose($fh);
            file_put_contents($dir . '/yellowcap-mail-public.txt',
                'v=DKIM1; k=rsa; p=' . preg_replace('/-----[^-]+-----|\s+/', '', $public) . "\n");
        }
    }
    return openssl_pkey_get_private((string)@file_get_contents($file)) ?: null;
}

/** Returns the DKIM-Signature header line. $headers is an ordered list of name => value. */
function site_mail_signature(array $headers, string $body, string $dir): ?string {
    $key = site_mail_key($dir);
    if (!$key) return null;

    // "relaxed" form: collapse spaces, drop trailing blanks, end with a single line break.
    $body = preg_replace('/\r\n|\r|\n/', "\r\n", $body);
    $body = preg_replace('/[ \t]+/', ' ', $body);
    $body = preg_replace('/ (?=\r\n|$)/D', '', $body);
    $body = rtrim($body, "\r\n");
    $body = $body === '' ? '' : $body . "\r\n";

    $relax = fn(string $n, string $v) => strtolower($n) . ':' . trim(preg_replace('/\s+/', ' ', $v));
    $signed = '';
    foreach ($headers as $n => $v) $signed .= $relax($n, $v) . "\r\n";

    $value = 'v=1; a=rsa-sha256; c=relaxed/relaxed; d=' . SIGN_DOMAIN . '; s=' . SIGN_SELECTOR
           . '; t=' . time() . '; h=' . strtolower(implode(':', array_keys($headers)))
           . '; bh=' . base64_encode(hash('sha256', $body, true)) . '; b=';
    if (!openssl_sign($signed . $relax('DKIM-Signature', $value), $sig, $key, OPENSSL_ALGO_SHA256)) return null;
    return 'DKIM-Signature: ' . str_replace('; ', ";\r\n ", $value) . rtrim(chunk_split(base64_encode($sig), 70, "\r\n "));
}
