<?php
namespace App\Services;

/**
 * Publisher seller declarations are public data. Serve from Laravel rather
 * than relying on root-level .txt assets (LiteSpeed may deny static files).
 */
final class AppAdsTxt {
    public function __construct(private Settings $settings) {}

    public static function defaultContent(): string {
        if (!preg_match('#^ca-app-pub-([0-9]{16})~[0-9]{10}$#D', AdConfiguration::ANDROID_APP_ID, $m)) {
            throw new \RuntimeException('The production AdMob App ID does not contain a valid publisher ID.');
        }
        return 'google.com, pub-'.$m[1].", DIRECT, f08c47fec0942fa0\n";
    }

    public function content(): string {
        $stored = $this->settings->get('app_ads_txt');
        return is_string($stored) && trim($stored) !== '' ? $stored : self::defaultContent();
    }

    public static function normalize(string $raw): string {
        if (strlen($raw) > 8192 || str_contains($raw, "\0")) {
            throw new \RuntimeException('app-ads.txt is too large or contains invalid bytes.');
        }
        $normalized = [];
        $hasAdMob = false;
        $lines = preg_split('/\r\n|\r|\n/', $raw);
        if (count($lines) > 100) {
            throw new \RuntimeException('app-ads.txt supports at most 100 lines.');
        }
        foreach ($lines as $n => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = array_map('trim', explode(',', $line));
            if (count($parts) < 3 || count($parts) > 4
                || !filter_var($parts[0], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || !preg_match('/^[a-zA-Z0-9_.-]{1,160}$/D', $parts[1])
                || !in_array(strtoupper($parts[2]), ['DIRECT', 'RESELLER'], true)
                || (isset($parts[3]) && !preg_match('/^[a-zA-Z0-9]{1,100}$/D', $parts[3]))) {
                throw new \RuntimeException('Invalid app-ads.txt seller entry on line '.($n + 1).'.');
            }
            $parts[0] = strtolower($parts[0]);
            $parts[2] = strtoupper($parts[2]);
            if ($parts[0] === 'google.com' && preg_match('/^pub-[0-9]{16}$/D', $parts[1])
                && $parts[2] === 'DIRECT'
                && ($parts[3] ?? '') === 'f08c47fec0942fa0') {
                $hasAdMob = true;
            }
            $normalized[] = implode(', ', $parts);
        }
        if (!$hasAdMob) {
            throw new \RuntimeException('A valid Google AdMob DIRECT entry with the publisher ID and certification ID is required.');
        }
        return implode("\n", array_unique($normalized))."\n";
    }
}
