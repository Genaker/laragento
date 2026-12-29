<?php

namespace Laragento\Payments;

use Laragento\Modules\ModuleException;
use Laragento\Modules\Secrets;

/**
 * A payment from a bank account in the USA (ACH, "eCheck"): the customer gives the routing number and the number of the account.
 *
 * The number of the account is in the order only encrypted with the key of the shop, everybody sees its last 4 digits. The money is taken by your
 * own process: Payments::waiting('bankaccount'), Payments::account($number), and then Payments::confirm() or Payments::decline().
 */
class BankAccount extends Manual
{
    private const TYPES = ['checking' => 'Checking', 'savings' => 'Savings'];

    public function code(): string
    {
        return 'bankaccount';
    }

    public function title(): string
    {
        return (string) $this->setting('title', 'Bank account');
    }

    /** Banks want the customer to agree with it */
    public function text(): string
    {
        return (string) $this->setting('text', 'By placing the order you allow us to take its total from this account once. The order is pending until the money comes.');
    }

    public function supports(string $currency): bool
    {
        return $currency === 'USD';
    }

    public function fields(): array
    {
        return [
            'holder' => ['label' => 'Name on the account', 'autocomplete' => 'name'],
            'type' => ['label' => 'Type of the account', 'options' => self::TYPES],
            'routing' => ['label' => 'Routing number', 'numeric' => true],
            'account' => ['label' => 'Account number', 'numeric' => true],
        ];
    }

    public function read(#[\SensitiveParameter] array $details): array
    {
        $text = fn (string $name) => is_scalar($details[$name] ?? null) ? trim((string) $details[$name]) : '';
        $digits = fn (string $name) => preg_replace('/[\s-]+/', '', $text($name));
        [$holder, $type, $routing, $account] = [$text('holder'), $text('type') ?: 'checking', $digits('routing'), $digits('account')];
        if ($holder === '' || mb_strlen($holder) > 32) {
            throw new ModuleException('Write the name on the account, up to 32 letters');
        }
        if (! isset(self::TYPES[$type])) {
            throw new ModuleException('Choose the type of the account');
        }
        if (! self::isRouting($routing)) {
            throw new ModuleException('The routing number is wrong');
        }
        if (! preg_match('/^\d{4,17}$/D', $account)) {
            throw new ModuleException('The account number is wrong');
        }
        $last = substr($account, -4);

        return [
            'row' => [
                'echeck_account_name' => $holder, 'echeck_account_type' => $type, 'echeck_routing_number' => $routing,
                'cc_number_enc' => Secrets::make()->encrypt($account), 'cc_last_4' => $last,
            ],
            'about' => ['account' => self::TYPES[$type]." •••• {$last}"],
        ];
    }

    /** 9 digits, and the last one is a check of the others */
    private static function isRouting(string $number): bool
    {
        if (! preg_match('/^\d{9}$/D', $number) || (int) $number === 0) {
            return false;
        }
        $sum = 0;
        foreach (str_split($number) as $place => $digit) {
            $sum += (int) $digit * [3, 7, 1][$place % 3];
        }

        return $sum % 10 === 0;
    }
}
