<?php

namespace Tests;

use Laragento\Payments\FormGateway;
use Laragento\Payments\Result;

/** A provider whose form is on our page: the card "good" is paid, "lost" is paid without an answer, others are declined */
class TestForm extends FormGateway
{
    /** @var array<string, Result> what was paid */
    public static array $paid = [];

    public static int $asked = 0;

    public static ?string $ip = null;

    public static function reset(): void
    {
        [self::$paid, self::$asked] = [[], 0];
    }

    public function code(): string
    {
        return 'testform';
    }

    public function form(float $amount, string $currency): string
    {
        return "<i>{$amount} {$currency}</i>";
    }

    public function pay(string $id, float $amount, string $currency, array $fields): Result
    {
        self::$asked++;
        self::$ip = $fields['ip'] ?? null;
        $card = $fields['nonce'] ?? '';
        if (! in_array($card, ['good', 'lost'], true)) {
            return Result::failed('The card was declined');
        }
        self::$paid[$id] = Result::paid("T-{$id}", $amount, $currency);

        return $card === 'good' ? self::$paid[$id] : throw $this->broken('no answer');
    }

    public function check(string $id, bool $isWanted = true): Result
    {
        return self::$paid[$id] ?? Result::open();
    }

    public function refund(string $transaction, float $amount, string $currency, string $id): string
    {
        return "refund-{$transaction}";
    }
}
