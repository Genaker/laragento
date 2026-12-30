<?php

namespace App;

use Laragento\Modules\Currencies;
use Laragento\Modules\Settings;

/** How sums, texts and times are written in the admin panel and in the letters. In the templates it is $format */
class Format
{
    /** In the base currency of the shop when no other is named */
    public function money(float $sum, ?string $currency = null): string
    {
        return Currencies::make()->format($sum, $currency ?: Currencies::make()->base(), str_replace('-', '_', app()->getLocale()));
    }

    /** A balance is kept in cents */
    public function cents(int $cents): string
    {
        return $this->money($cents / 100);
    }

    /** Names of products may have &trade; and other letters of HTML. The page escapes the text again */
    public function text(?string $value): string
    {
        return html_entity_decode((string) $value, ENT_QUOTES);
    }

    /** Magento keeps UTC, people see the time of the shop */
    public function time(?string $utc): string
    {
        return $utc ? (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(Settings::make()->now()->getTimezone())->format('Y-m-d H:i') : '';
    }
}
