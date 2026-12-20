<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Services;

use App\Modules\MobileApp\Contracts\OtpSender;
use App\Modules\MobileApp\Support\SaudiPhone;
use App\Services\TwilioWhatsAppService;

/**
 * Sends login codes through the platform's existing gateways: Twilio SMS, or WhatsApp
 * (the WhatsApp module when connected, otherwise the legacy Twilio WhatsApp settings).
 */
class TwilioOtpSender implements OtpSender
{
    public function __construct(private readonly TwilioWhatsAppService $gateway) {}

    public function send(string $phone, string $message, string $channel): bool
    {
        $to = SaudiPhone::international($phone);

        $result = $channel === 'whatsapp'
            ? $this->gateway->sendWhatsApp($to, $message, 'mobile_app_otp')
            : $this->gateway->sendSms($to, $message);

        return $result !== false && $result !== null;
    }
}
