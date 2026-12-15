<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Fulfillment;

use OceanViewFlats\Domain\Quote\Quote;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Security\PiiMasker;
use OceanViewFlats\Domain\Support\PathResolver;

/**
 * Default renderer for localized Direct Reservation hold-receipt emails.
 */
final class DirectHoldEmailRenderer implements DirectHoldEmailRendererInterface
{
    private const ADMIN_RESERVATIONS_BASE_URL = 'https://admin.oceanviewflats.com/reservations/';

    /**
     * @var array<string, array<string, mixed>>
     */
    private readonly array $translations;

    /**
     * @param array<string, array<string, mixed>>|null $translations
     */
    public function __construct(?array $translations = null)
    {
        $this->translations = $translations ?? PathResolver::loadTranslations();
    }

    public function renderGuestSubject(Reservation $reservation): string
    {
        $tpl = $this->trans(
            $reservation->lang,
            'booking',
            'email_subject_guest',
            'Your Direct Reservation Hold for OceanViewFlats %s'
        );

        return sprintf($tpl, $reservation->propertyId);
    }

    public function renderHostSubject(Reservation $reservation): string
    {
        return sprintf(
            'NEW DIRECT RESERVATION HOLD: Prop %s (%s) - [%s]',
            $reservation->propertyId,
            $reservation->guestName,
            strtoupper($reservation->lang)
        );
    }

    public function renderHoldEmailHtml(Reservation $reservation, Quote $quote): string
    {
        $lang = $reservation->lang;
        $safeGuestName = htmlspecialchars($reservation->guestName, ENT_QUOTES, 'UTF-8');
        $safePropertyId = htmlspecialchars($reservation->propertyId, ENT_QUOTES, 'UTF-8');
        $safeUid = htmlspecialchars($reservation->reservationUid, ENT_QUOTES, 'UTF-8');
        $checkInStr = htmlspecialchars($reservation->checkIn, ENT_QUOTES, 'UTF-8');
        $checkOutStr = htmlspecialchars($reservation->checkOut, ENT_QUOTES, 'UTF-8');

        $copFormatter = '$ ' . number_format($quote->totalCop(), 0, ',', '.') . ' COP';
        $accommodationFormatted = '$ ' . number_format($quote->accommodationTotalCop(), 0, ',', '.') . ' COP';
        $cleaningFormatted = '$ ' . number_format($quote->cleaningFeeCop(), 0, ',', '.') . ' COP';

        $emailTitle = $this->trans($lang, 'booking', 'email_title', 'Direct Reservation Hold');
        $emailIntro = sprintf(
            $this->trans($lang, 'booking', 'email_intro', 'Dear %s,'),
            $safeGuestName
        );
        $emailReceived = $this->trans(
            $lang,
            'booking',
            'email_received',
            'We have received your Direct Reservation and placed a temporary hold. Here is your stay summary:'
        );
        $emailSummary = $this->trans($lang, 'booking', 'email_summary', 'Stay Summary');
        $emailProperty = $this->trans($lang, 'booking', 'email_property', 'Property');
        $emailCode = $this->trans($lang, 'booking', 'email_code', 'Reservation UID');
        $emailBreakdown = $this->trans($lang, 'booking', 'email_breakdown', 'Quote Breakdown');
        $emailAccommodation = $this->trans($lang, 'booking', 'email_accommodation', 'Accommodation');
        $emailCleaning = $this->trans($lang, 'booking', 'email_cleaning', 'Cleaning Fee');
        $emailTotal = $this->trans($lang, 'booking', 'email_total', 'Total');
        $emailFooter = $this->trans(
            $lang,
            'booking',
            'email_footer',
            'We will contact you shortly to confirm receipt of payment.'
        );
        $stayNightsLabel = sprintf(
            $this->trans($lang, 'booking', 'email_nights', '%d nights'),
            $quote->nightsCount()
        );
        $langUpper = strtoupper($lang);

        return "
<html>
<head>
  <style>
    body { font-family: sans-serif; color: #333; line-height: 1.6; }
    .container { max-width: 600px; margin: 0 auto; border: 1px solid #eee; border-radius: 12px; overflow: hidden; }
    .header { background-color: #f8fafc; padding: 24px; border-bottom: 1px solid #eee; text-align: center; }
    .body { padding: 24px; }
    .card { background-color: #f8fafc; padding: 16px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #e2e8f0; }
    .table { width: 100%; margin-top: 10px; border-collapse: collapse; }
    .table td { padding: 8px 0; border-bottom: 1px solid #edf2f7; }
    .table .bold { font-weight: bold; }
    .text-right { text-align: right; }
    .footer { font-size: 11px; color: #999; padding: 20px; text-align: center; border-top: 1px solid #eee; }
  </style>
</head>
<body>
  <div class='container'>
    <div class='header'>
      <h2 style='margin:0;color:#0f172a;'>{$emailTitle}</h2>
      <p style='margin:5px 0 0 0;color:#64748b;'>OceanViewFlats Santa Marta</p>
    </div>
    <div class='body'>
      <p>{$emailIntro}</p>
      <p>{$emailReceived}</p>

      <div class='card'>
        <h3 style='margin:0 0 10px 0;color:#0f172a;font-size:16px;'>{$emailSummary}</h3>
        <table width='100%' class='table'>
          <tr><td><strong>{$emailProperty}:</strong></td><td class='text-right'>OceanViewFlats {$safePropertyId}</td></tr>
          <tr><td><strong>{$emailCode}:</strong></td><td class='text-right'><code style='background:#f1f5f9;padding:2px 6px;border-radius:4px;'>{$safeUid}</code></td></tr>
          <tr><td><strong>Check-In:</strong></td><td class='text-right'>{$checkInStr}</td></tr>
          <tr><td><strong>Check-Out:</strong></td><td class='text-right'>{$checkOutStr}</td></tr>
          <tr><td><strong>Estadía / Stay:</strong></td><td class='text-right'>{$stayNightsLabel}</td></tr>
        </table>
      </div>

      <div class='card'>
        <h3 style='margin:0 0 10px 0;color:#0f172a;font-size:16px;'>{$emailBreakdown}</h3>
        <table width='100%' class='table'>
          <tr><td>{$emailAccommodation}:</td><td class='text-right'>{$accommodationFormatted}</td></tr>
          <tr><td>{$emailCleaning}:</td><td class='text-right'>{$cleaningFormatted}</td></tr>
          <tr style='font-size:18px;font-weight:bold;'><td style='border-bottom:none;'>{$emailTotal}:</td><td class='text-right' style='border-bottom:none;color:#059669;'>{$copFormatter}</td></tr>
        </table>
      </div>

      <p>{$emailFooter}</p>

      <p style='font-size:13px;color:#64748b;'><em>Language Code: {$langUpper}.</em></p>
    </div>
    <div class='footer'>
      &copy; 2026 OceanViewFlats. Calle 26 # 2-80, Playa Salguero, Santa Marta, Colombia.
    </div>
  </div>
</body>
</html>
";
    }

    public function renderHostNotificationHtml(Reservation $reservation, Quote $quote): string
    {
        $safeGuestName = htmlspecialchars($reservation->guestName, ENT_QUOTES, 'UTF-8');
        $maskedEmail = PiiMasker::maskEmail($reservation->guestEmail);
        $safeGuestEmail = htmlspecialchars(($maskedEmail !== null && $maskedEmail !== '') ? $maskedEmail : 'N/A', ENT_QUOTES, 'UTF-8');
        $maskedPhone = PiiMasker::maskPhone($reservation->guestPhone);
        $safeGuestPhone = htmlspecialchars(($maskedPhone !== null && $maskedPhone !== '') ? $maskedPhone : 'N/A', ENT_QUOTES, 'UTF-8');
        $safePropertyId = htmlspecialchars($reservation->propertyId, ENT_QUOTES, 'UTF-8');
        $safeUid = htmlspecialchars($reservation->reservationUid, ENT_QUOTES, 'UTF-8');
        $checkInStr = htmlspecialchars($reservation->checkIn, ENT_QUOTES, 'UTF-8');
        $checkOutStr = htmlspecialchars($reservation->checkOut, ENT_QUOTES, 'UTF-8');
        $nights = $quote->nightsCount();
        $langUpper = htmlspecialchars(strtoupper($reservation->lang), ENT_QUOTES, 'UTF-8');
        $adminUrl = htmlspecialchars(
            self::ADMIN_RESERVATIONS_BASE_URL . rawurlencode($reservation->reservationUid),
            ENT_QUOTES,
            'UTF-8'
        );

        $copFormatter = '$ ' . number_format($quote->totalCop(), 0, ',', '.') . ' COP';
        $accommodationFormatted = '$ ' . number_format($quote->accommodationTotalCop(), 0, ',', '.') . ' COP';
        $cleaningFormatted = '$ ' . number_format($quote->cleaningFeeCop(), 0, ',', '.') . ' COP';

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <style>
    body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f8fafc; color: #1e293b; margin: 0; padding: 0; line-height: 1.6; }
    .container { max-width: 600px; margin: 32px auto; background-color: #ffffff; border-radius: 16px; overflow: hidden; border: 1px solid #e2e8f0; }
    .header { background-color: #0f172a; padding: 24px; text-align: center; color: #ffffff; }
    .content { padding: 28px 24px; }
    .card { background-color: #f8fafc; padding: 20px; border-radius: 12px; margin-bottom: 20px; border: 1px solid #e2e8f0; }
    .row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #edf2f7; font-size: 14px; }
    .row:last-child { border-bottom: none; }
    .cta-container { text-align: center; margin: 24px 0 8px 0; }
    .btn { display: inline-block; padding: 12px 24px; background-color: #0f172a; color: #ffffff !important; text-decoration: none; border-radius: 8px; font-weight: 700; font-size: 14px; }
    .footer { text-align: center; padding: 20px; font-size: 12px; color: #94a3b8; border-top: 1px solid #e2e8f0; }
    code { background-color: #f1f5f9; padding: 2px 6px; border-radius: 4px; font-family: monospace; font-size: 13px; color: #0f172a; }
  </style>
</head>
<body>
  <div class="container">
    <div class="header">
      <h2 style="margin:0;color:#ffffff;">New Direct Reservation Hold</h2>
      <p style="margin:4px 0 0 0;font-size:13px;color:#94a3b8;">OceanViewFlats Property Management</p>
    </div>
    <div class="content">
      <p>A temporary direct reservation hold has been placed and is awaiting payment settlement.</p>
      <div class="card">
        <div class="row"><span>Property</span><strong>OceanViewFlats {$safePropertyId}</strong></div>
        <div class="row"><span>Reservation UID</span><strong><code>{$safeUid}</code></strong></div>
        <div class="row"><span>Primary Guest</span><strong>{$safeGuestName}</strong></div>
        <div class="row"><span>Guest Email</span><strong>{$safeGuestEmail}</strong></div>
        <div class="row"><span>Guest Phone</span><strong>{$safeGuestPhone}</strong></div>
        <div class="row"><span>Check-In</span><strong>{$checkInStr}</strong></div>
        <div class="row"><span>Check-Out</span><strong>{$checkOutStr}</strong></div>
        <div class="row"><span>Nights</span><strong>{$nights} nights</strong></div>
        <div class="row"><span>Accommodation</span><strong>{$accommodationFormatted}</strong></div>
        <div class="row"><span>Cleaning Fee</span><strong>{$cleaningFormatted}</strong></div>
        <div class="row"><span>Total Quote</span><strong style="color:#059669;">{$copFormatter}</strong></div>
        <div class="row"><span>Guest Language</span><strong>{$langUpper}</strong></div>
      </div>
      <div class="cta-container">
        <a href="{$adminUrl}" class="btn">View Reservation in Admin Console</a>
      </div>
    </div>
    <div class="footer">
      OceanViewFlats Automated Fulfillment Dispatch
    </div>
  </div>
</body>
</html>
HTML;
    }

    private function trans(string $lang, string $section, string $key, string $fallback): string
    {
        if (isset($this->translations[$lang][$section][$key]) && is_string($this->translations[$lang][$section][$key])) {
            return $this->translations[$lang][$section][$key];
        }
        if (isset($this->translations['en'][$section][$key]) && is_string($this->translations['en'][$section][$key])) {
            return $this->translations['en'][$section][$key];
        }
        return $fallback;
    }
}
