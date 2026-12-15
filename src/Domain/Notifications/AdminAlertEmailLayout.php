<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Security\PiiMasker;
use Throwable;

/**
 * Shared HTML layout, sanitization, escaping, timestamp, PII masking, and COP formatting
 * helpers for Admin Notification email renderers (ADR 0012 / ADR 0017).
 */
final class AdminAlertEmailLayout
{
    public const DEFAULT_FOOTER_TEXT = 'OceanViewFlats Admin Notifications &middot; Operational Alert (ADR 0012 PII-Masked)';

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    public static function sanitizeHeaderFragment(string $value): string
    {
        $clean = preg_replace('/[\r\n\t\x00-\x1F\x7F]+/', '', $value) ?? $value;

        return trim($clean);
    }

    public static function stripNewlines(string $value): string
    {
        $cleaned = preg_replace('/[\r\n]+/', ' ', $value);

        return trim($cleaned ?? $value);
    }

    public static function sanitizeSingleLine(string $value, int $maxLength = 160): string
    {
        $clean = trim(preg_replace('/[\r\n\t\x00-\x1F\x7F]+/', ' ', $value) ?? $value);
        if (strlen($clean) > $maxLength) {
            return substr($clean, 0, max(1, $maxLength - 3)) . '...';
        }

        return $clean;
    }

    /**
     * Strips control characters, URL query strings & fragments (such as Airbnb iCal ?t=/?s=
     * tokens or portal check tokens), and optionally masks embedded email addresses before
     * rendering diagnostic error messages in Admin Notifications.
     */
    public static function sanitizeDiagnosticMessage(
        string $message,
        string $fallback = 'Operational failure.',
        bool $maskEmails = true,
        int $maxLength = 300
    ): string {
        $singleLine = preg_replace('/[\r\n\t\x00-\x1F\x7F]+/', ' ', $message) ?? $message;
        $strippedUrls = preg_replace('/(https?:\/\/[^\s?#]+)(?:\?[^\s#]*)?(?:#[^\s]*)?/i', '$1', $singleLine) ?? $singleLine;

        if ($maskEmails) {
            $strippedUrls = preg_replace_callback(
                '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/',
                static fn (array $matches): string => (string) (PiiMasker::maskEmail($matches[0]) ?? '****'),
                $strippedUrls
            ) ?? $strippedUrls;
        }

        $trimmed = trim($strippedUrls);
        if (strlen($trimmed) > $maxLength) {
            return substr($trimmed, 0, max(1, $maxLength - 3)) . '...';
        }

        return $trimmed !== '' ? $trimmed : $fallback;
    }

    public static function formatBogotaTimestamp(DateTimeImmutable $timestamp): string
    {
        return $timestamp
            ->setTimezone(new DateTimeZone('America/Bogota'))
            ->format('Y-m-d H:i:s \C\O\T');
    }

    /**
     * Parses an optional ISO-8601 or `Y-m-d H:i:s` timestamp and formats it in America/Bogota (COT).
     * Naive timestamps without an explicit offset are interpreted in America/Bogota.
     */
    public static function formatOptionalBogotaTimestamp(
        ?string $timestamp,
        string $emptyFallback = 'Never'
    ): string {
        if ($timestamp === null || trim($timestamp) === '') {
            return $emptyFallback;
        }

        $trimmed = trim($timestamp);
        $bogotaTz = new DateTimeZone('America/Bogota');

        $naive = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $trimmed, $bogotaTz);
        if ($naive instanceof DateTimeImmutable && $naive->format('Y-m-d H:i:s') === $trimmed) {
            return self::formatBogotaTimestamp($naive);
        }

        try {
            return self::formatBogotaTimestamp(new DateTimeImmutable($trimmed, $bogotaTz));
        } catch (Throwable) {
            return self::sanitizeSingleLine($trimmed);
        }
    }

    public static function formatCop(float $amount): string
    {
        $rounded = (int) round($amount);
        if ($rounded < 0) {
            return '-$ ' . number_format(abs($rounded), 0, ',', '.') . ' COP';
        }

        return '$ ' . number_format($rounded, 0, ',', '.') . ' COP';
    }

    public static function formatSignedCop(float $amount): string
    {
        $rounded = (int) round($amount);
        if ($rounded === 0) {
            return '$ 0 COP';
        }
        $sign = $rounded > 0 ? '+' : '-';

        return sprintf('%s$ %s COP', $sign, number_format(abs($rounded), 0, ',', '.'));
    }

    public static function formatCurrencyAmount(float $amount, string $currency): string
    {
        $cleanCurrency = strtoupper(trim($currency));
        if ($cleanCurrency === '' || $cleanCurrency === 'COP') {
            return self::formatCop($amount);
        }

        return number_format($amount, 2, '.', ',') . ' ' . $cleanCurrency;
    }

    public static function maskEmailOrFallback(?string $email, string $fallback = 'N/A'): string
    {
        $masked = PiiMasker::maskEmail($email);

        return ($masked !== null && $masked !== '') ? $masked : $fallback;
    }

    public static function maskPhoneOrFallback(?string $phone, string $fallback = 'N/A'): string
    {
        $masked = PiiMasker::maskPhone($phone);

        return ($masked !== null && $masked !== '') ? $masked : $fallback;
    }

    /**
     * Renders key-value detail table rows. Labels are escaped automatically; values
     * are expected to be pre-escaped HTML fragments (allowing safe `<code>` or `&rarr;`).
     *
     * @param array<string, string> $rows
     */
    public static function renderDetailRows(array $rows, string $labelWidth = '42%'): string
    {
        $safeWidth = self::escape($labelWidth);
        $html = '';
        foreach ($rows as $label => $valueHtml) {
            $safeLabel = self::escape($label);
            $html .= sprintf(
                '<tr><td style="padding:8px 0;border-bottom:1px solid #e2e8f0;color:#64748b;font-size:13px;font-weight:600;width:%s;">%s</td>'
                . '<td style="padding:8px 0;border-bottom:1px solid #e2e8f0;color:#0f172a;font-size:13px;text-align:right;word-break:break-word;">%s</td></tr>',
                $safeWidth,
                $safeLabel,
                $valueHtml
            );
        }

        return $html;
    }

    /**
     * Renders the standard OceanViewFlats single-card HTML layout for immediate Admin Alert emails.
     */
    public static function renderLayout(
        string $headerBg,
        string $badgeLabel,
        string $titleHtml,
        string $leadHtml,
        string $detailRowsHtml,
        string $noticeBg,
        string $noticeBorder,
        string $noticeColor,
        string $noticeText,
        string $ctaUrl,
        string $ctaBg,
        string $ctaLabel,
        string $footerHtml = self::DEFAULT_FOOTER_TEXT
    ): string {
        $safeBadge = self::escape($badgeLabel);
        $safeNotice = self::escape($noticeText);
        $safeCtaLabel = self::escape($ctaLabel);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>{$titleHtml}</title>
</head>
<body style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;background-color:#f8fafc;color:#1e293b;margin:0;padding:24px 12px;line-height:1.55;">
  <div style="max-width:600px;margin:0 auto;background-color:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e2e8f0;">
    <div style="background-color:{$headerBg};padding:24px 28px;color:#ffffff;">
      <div style="font-size:11px;letter-spacing:0.08em;text-transform:uppercase;font-weight:700;opacity:0.9;margin-bottom:6px;">{$safeBadge}</div>
      <h1 style="margin:0;font-size:20px;line-height:1.3;color:#ffffff;">{$titleHtml}</h1>
    </div>
    <div style="padding:26px 28px;">
      <p style="margin:0 0 20px 0;font-size:14px;color:#334155;">{$leadHtml}</p>
      <div style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 18px;margin-bottom:20px;">
        <table role="presentation" style="width:100%;border-collapse:collapse;">
          {$detailRowsHtml}
        </table>
      </div>
      <div style="background-color:{$noticeBg};border:1px solid {$noticeBorder};border-radius:10px;padding:14px 16px;font-size:13px;color:{$noticeColor};margin-bottom:24px;">
        {$safeNotice}
      </div>
      <div style="text-align:center;">
        <a href="{$ctaUrl}" style="display:inline-block;background-color:{$ctaBg};color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;padding:12px 22px;border-radius:8px;">{$safeCtaLabel}</a>
      </div>
    </div>
    <div style="padding:16px 28px;text-align:center;font-size:12px;color:#94a3b8;border-top:1px solid #e2e8f0;">
      {$footerHtml}
    </div>
  </div>
</body>
</html>
HTML;
    }
}
