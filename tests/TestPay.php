<?php

namespace Tests;

use Illuminate\Http\Request;
use Laragento\Payments\Gateway;
use Laragento\Payments\GatewayException;
use Laragento\Payments\Payment;
use Laragento\Payments\Result;

/** A provider that answers what the test wants */
class TestPay extends Gateway
{
    public static ?Result $says = null;

    /** @var array<string, Result> ID of a payment => another answer about it */
    public static array $saysOf = [];

    protected const WHOLE = ['JPY'];

    public static bool $isBroken = false;

    public static ?Payment $started = null;

    /** the payment whose money went back */
    public static ?string $refunded = null;

    /** @var string[] what was asked, in the order */
    public static array $asked = [];

    public static function reset(): void
    {
        [self::$says, self::$saysOf, self::$isBroken, self::$started, self::$refunded, self::$asked] = [null, [], false, null, null, []];
    }

    public function code(): string
    {
        return 'testpay';
    }

    public function start(Payment $payment): array
    {
        self::$asked[] = 'start';
        if (self::$isBroken) {
            throw $this->broken('no answer');
        }
        self::$started = $payment;

        return ['id' => "{$payment->number}-{$payment->key}", 'url' => "https://pay.example.com/{$payment->key}"];
    }

    public function check(string $id, bool $isWanted = true): Result
    {
        self::$asked[] = $isWanted ? 'check' : 'last check';

        return self::$isBroken ? throw $this->broken('no answer') : self::$saysOf[$id] ?? self::$says ?? Result::open();
    }

    public function close(string $id): void
    {
        self::$asked[] = 'close';
    }

    public function notice(Request $request): ?string
    {
        return $request->header('Signature') === 'good' ? $request->input('payment') : throw $this->broken('the signature is wrong');
    }

    public function refund(string $transaction, float $amount, string $currency, string $id): string
    {
        self::$asked[] = "refund {$amount} {$currency}";
        self::$refunded = $id;

        return self::$isBroken ? throw $this->broken('no answer') : "refund-{$transaction}";
    }
}
