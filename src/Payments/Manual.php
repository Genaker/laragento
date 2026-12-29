<?php

namespace Laragento\Payments;

/**
 * A payment that nobody makes at the checkout: the customer leaves some details, the order is "Pending", and the money comes later. Your own
 * process, whatever the bank wants, says the end of it: Payments::confirm() or Payments::decline().
 */
abstract class Manual extends Method
{
    /** @return array name => ['label' => ..., 'options' => [value => label] for a choice, 'autocomplete', 'numeric'] what the customer fills in */
    abstract public function fields(): array;

    /**
     * Checks what the customer has filled in; a mistake is a ModuleException with the reason for the customer
     *
     * @return array{row: array, about: array} columns of sales_order_payment, and what everybody may see, for example the last digits
     */
    abstract public function read(#[\SensitiveParameter] array $details): array;
}
