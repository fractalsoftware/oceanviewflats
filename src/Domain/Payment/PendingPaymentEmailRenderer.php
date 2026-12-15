<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Payment;

use OceanViewFlats\Domain\Quote\Quote;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Security\PiiMasker;
use OceanViewFlats\Domain\Support\PathResolver;

/**
 * Default implementation of PendingPaymentEmailRendererInterface.
 * Produces responsive, localized HTML email templates with cash voucher / PSE clearing details.
 */
final class PendingPaymentEmailRenderer implements PendingPaymentEmailRendererInterface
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

    /**
     * @inheritDoc
     */
    public function renderPendingEmailHtml(
        Reservation $reservation,
        Quote $quote,
        PaymentGatewayResult $gatewayResult
    ): string {
        $lang = $reservation->lang;
        $copFormatter = '$ ' . number_format($reservation->totalPrice, 0, ',', '.') . ' COP';
        $safeGuestName = htmlspecialchars($reservation->guestName, ENT_QUOTES, 'UTF-8');
        $safePropertyId = htmlspecialchars($reservation->propertyId, ENT_QUOTES, 'UTF-8');
        $safeUid = htmlspecialchars($reservation->reservationUid, ENT_QUOTES, 'UTF-8');
        $safeGuestPhone = htmlspecialchars($reservation->guestPhone, ENT_QUOTES, 'UTF-8');
        $checkInStr = htmlspecialchars($reservation->checkIn, ENT_QUOTES, 'UTF-8');
        $checkOutStr = htmlspecialchars($reservation->checkOut, ENT_QUOTES, 'UTF-8');
        $nightsCount = $quote->nightsCount();

        $emailTitle = $this->trans($lang, 'booking', 'email_title', 'Booking Inquiry');
        $emailReceived = $this->trans(
            $lang,
            'booking',
            'email_received',
            'We have successfully received your direct booking inquiry and placed a temporary hold. Here is your stay summary:'
        );
        $emailSummary = $this->trans($lang, 'booking', 'email_summary', 'Stay Summary');
        $emailProperty = $this->trans($lang, 'booking', 'email_property', 'Property');
        $emailCode = $this->trans($lang, 'booking', 'email_code', 'Reservation Code');
        $emailTotal = $this->trans($lang, 'booking', 'email_total', 'Total');
        $emailFooter = $this->trans(
            $lang,
            'booking',
            'email_footer',
            'We will contact you shortly to confirm receipt of payment.'
        );

        $voucherHtml = '';
        if ($gatewayResult->verificationCode !== null && $gatewayResult->verificationCode !== '') {
            $safeCode = htmlspecialchars($gatewayResult->verificationCode, ENT_QUOTES, 'UTF-8');
            $voucherHtml .= "<div class='item-row'><span>Verification Code</span><strong>{$safeCode}</strong></div>";
        }
        if ($gatewayResult->barcode !== null && $gatewayResult->barcode !== '') {
            $safeBarcode = htmlspecialchars($gatewayResult->barcode, ENT_QUOTES, 'UTF-8');
            $voucherHtml .= "<div class='item-row'><span>Barcode / Reference</span><strong>{$safeBarcode}</strong></div>";
        }
        if ($gatewayResult->externalResourceUrl !== null && $gatewayResult->externalResourceUrl !== '') {
            $safeUrl = htmlspecialchars($gatewayResult->externalResourceUrl, ENT_QUOTES, 'UTF-8');
            $voucherHtml .= "<div class='item-row'><span>Voucher / Link</span><strong><a href='{$safeUrl}' target='_blank'>View / Complete Payment</a></strong></div>";
        }

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
  <style>
    body { font-family: 'Helvetica Neue', Arial, sans-serif; background-color: #f8fafc; color: #1e293b; margin: 0; padding: 0; }
    .container { max-width: 600px; margin: 40px auto; background-color: #ffffff; border-radius: 16px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); border: 1px solid #e2e8f0; }
    .header { background-color: #0f172a; padding: 32px; text-align: center; }
    .header h1 { color: #ffffff; font-size: 24px; margin: 0; font-weight: 800; letter-spacing: -0.5px; }
    .content { padding: 32px; }
    .summary-card { background-color: #f1f5f9; padding: 24px; border-radius: 12px; margin-bottom: 24px; }
    .summary-title { font-weight: 700; font-size: 14px; text-transform: uppercase; color: #64748b; letter-spacing: 1px; margin-bottom: 16px; }
    .item-row { display: flex; justify-content: space-between; padding: 10px 0; border-bottom: 1px solid #e2e8f0; font-size: 15px; }
    .item-row:last-child { border-bottom: none; }
    .total-row { display: flex; justify-content: space-between; padding-top: 16px; margin-top: 16px; border-top: 2px solid #cbd5e1; font-size: 18px; font-weight: 800; }
    .footer { text-align: center; padding: 32px; background-color: #f8fafc; border-top: 1px solid #e2e8f0; font-size: 13px; color: #64748b; }
    .footer-note { font-size: 14px; color: #475569; margin-top: 20px; }
  </style>
</head>
<body>
  <div class='container'>
    <div class='header'>
      <h1>{$emailTitle}</h1>
    </div>
    <div class='content'>
      <p>Dear {$safeGuestName},</p>
      <p>{$emailReceived}</p>
      
      <div class='summary-card'>
        <div class='summary-title'>{$emailSummary}</div>
        <div class='item-row'><span>{$emailProperty}</span><strong>Apto {$safePropertyId}</strong></div>
        <div class='item-row'><span>{$emailCode}</span><strong>{$safeUid}</strong></div>
        <div class='item-row'><span>Stay Duration</span><strong>{$nightsCount} nights ({$checkInStr} / {$checkOutStr})</strong></div>
        <div class='item-row'><span>Guest Phone</span><strong>{$safeGuestPhone}</strong></div>
        {$voucherHtml}
        <div class='total-row'><span>{$emailTotal}</span><strong>{$copFormatter}</strong></div>
      </div>
      <p class='footer-note'>{$emailFooter}</p>
    </div>
    <div class='footer'>
      &copy; 2026 OceanViewFlats. All rights reserved.
    </div>
  </div>
</body>
</html>
HTML;
    }

    public function renderHostSubject(Reservation $reservation): string
    {
        return sprintf(
            'PENDING RESERVATION HOLD: Prop %s (%s) - [%s]',
            $reservation->propertyId,
            $reservation->guestName,
            strtoupper($reservation->lang)
        );
    }

    public function renderHostNotificationHtml(
        Reservation $reservation,
        Quote $quote,
        PaymentGatewayResult $gatewayResult
    ): string {
        $copFormatter = '$ ' . number_format($reservation->totalPrice, 0, ',', '.') . ' COP';
        $safeGuestName = htmlspecialchars($reservation->guestName, ENT_QUOTES, 'UTF-8');
        $maskedEmail = PiiMasker::maskEmail($reservation->guestEmail);
        $safeGuestEmail = htmlspecialchars(($maskedEmail !== null && $maskedEmail !== '') ? $maskedEmail : 'N/A', ENT_QUOTES, 'UTF-8');
        $maskedPhone = PiiMasker::maskPhone($reservation->guestPhone);
        $safeGuestPhone = htmlspecialchars(($maskedPhone !== null && $maskedPhone !== '') ? $maskedPhone : 'N/A', ENT_QUOTES, 'UTF-8');
        $safePropertyId = htmlspecialchars($reservation->propertyId, ENT_QUOTES, 'UTF-8');
        $safeUid = htmlspecialchars($reservation->reservationUid, ENT_QUOTES, 'UTF-8');
        $checkInStr = htmlspecialchars($reservation->checkIn, ENT_QUOTES, 'UTF-8');
        $checkOutStr = htmlspecialchars($reservation->checkOut, ENT_QUOTES, 'UTF-8');
        $nightsCount = $quote->nightsCount();
        $langUpper = htmlspecialchars(strtoupper($reservation->lang), ENT_QUOTES, 'UTF-8');
        $paymentMethod = $gatewayResult->paymentMethodId ?? $reservation->paymentMethodId ?? 'N/A';
        $safePaymentMethod = htmlspecialchars($paymentMethod !== '' ? $paymentMethod : 'N/A', ENT_QUOTES, 'UTF-8');
        $paymentId = $gatewayResult->paymentId ?? $reservation->mercadopagoPaymentId ?? 'N/A';
        $safePaymentId = htmlspecialchars($paymentId !== '' ? $paymentId : 'N/A', ENT_QUOTES, 'UTF-8');
        $safePaymentStatus = htmlspecialchars($gatewayResult->status !== '' ? $gatewayResult->status : 'pending', ENT_QUOTES, 'UTF-8');
        $adminUrl = htmlspecialchars(
            self::ADMIN_RESERVATIONS_BASE_URL . rawurlencode($reservation->reservationUid),
            ENT_QUOTES,
            'UTF-8'
        );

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
      <h2 style="margin:0;color:#ffffff;">Pending Reservation Hold</h2>
      <p style="margin:4px 0 0 0;font-size:13px;color:#94a3b8;">Awaiting Asynchronous Payment Settlement</p>
    </div>
    <div class="content">
      <p>A pending reservation hold has been created with asynchronous payment instructions (PSE / Cash Voucher).</p>
      <div class="card">
        <div class="row"><span>Property</span><strong>OceanViewFlats {$safePropertyId}</strong></div>
        <div class="row"><span>Reservation UID</span><strong><code>{$safeUid}</code></strong></div>
        <div class="row"><span>Primary Guest</span><strong>{$safeGuestName}</strong></div>
        <div class="row"><span>Guest Email</span><strong>{$safeGuestEmail}</strong></div>
        <div class="row"><span>Guest Phone</span><strong>{$safeGuestPhone}</strong></div>
        <div class="row"><span>Check-In</span><strong>{$checkInStr}</strong></div>
        <div class="row"><span>Check-Out</span><strong>{$checkOutStr}</strong></div>
        <div class="row"><span>Nights</span><strong>{$nightsCount} nights</strong></div>
        <div class="row"><span>Total Quote</span><strong style="color:#0d9488;">{$copFormatter}</strong></div>
        <div class="row"><span>Payment Method</span><strong>{$safePaymentMethod}</strong></div>
        <div class="row"><span>Payment ID</span><strong>{$safePaymentId}</strong></div>
        <div class="row"><span>Payment Status</span><strong>{$safePaymentStatus}</strong></div>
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

    /**
     * Resolves translation string with graceful fallback.
     */
    private function trans(string $lang, string $section, string $key, string $default): string
    {
        $langKey = strtolower($lang);
        if (isset($this->translations[$langKey][$section][$key])) {
            return (string) $this->translations[$langKey][$section][$key];
        }
        if (isset($this->translations['en'][$section][$key])) {
            return (string) $this->translations['en'][$section][$key];
        }
        return $default;
    }
}
