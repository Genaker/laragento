<?php

namespace Laragento\Modules;

use Illuminate\Container\Container;
use Laragento\Email\Template;

/**
 * The e-mails about an order, its invoices, shipments and refunds, with the settings of Stores > Configuration > Sales > Sales Emails: is
 * it on, who sends it, who gets a copy. When a template of Marketing > Email Templates is chosen there, it is used; otherwise the usual
 * one from here.
 *
 *   Emails::make()->sendOrder('000000123');       // with the mail of Laravel, only once for an order
 *   Emails::make()->sendInvoice('000000045');     // also sendShipment(), with the tracking numbers, and sendCreditmemo()
 *   Emails::make()->order('000000123');           // the subject, the HTML and the addresses, to send it in your own way
 *   Emails::make()->sendContact('Anna', 'anna@example.com', 'Where is my order?');   // the form "Contact us", to the shop
 *
 * With "Asynchronous sending" Magento sends the e-mails about orders itself, and then sendOrder() and the ones like it do nothing. For a
 * document that is made in the admin panel Magento sends the e-mail too.
 */
class Emails extends Module
{
    private const SUBJECTS = [
        'order' => 'Your %store_name order confirmation', 'invoice' => 'Invoice for your %store_name order',
        'shipment' => 'Your %store_name order has shipped', 'creditmemo' => 'Credit memo for your %store_name order',
    ];

    /**
     * @param string|null $url the address of your site for the links; without it the one of Magento
     * @return array|null ['to', 'name', 'from' => ['email', 'name'], 'copies' => ['bcc' or 'copy' => e-mails], 'subject', 'html']; null without such an order
     */
    public function order(string $number, ?string $url = null): ?array
    {
        $row = $this->table('sales_order')->where('increment_id', $number)->orderByDesc('entity_id')->first();

        return $row ? $this->aboutOrder('order', $row, $url) : null;
    }

    /** @param string $type invoice, shipment or creditmemo. @return array|null the same as order() */
    public function document(string $type, string $number, ?string $url = null): ?array
    {
        $document = $this->row($type, $number);
        $row = $document ? $this->table('sales_order')->where('entity_id', $document->order_id)->first() : null;

        return $row ? $this->aboutOrder($type, $row, $url, $document) : null;
    }

    /**
     * Sends it with the mail of Laravel. An order gets it once, whoever asks and how many times
     *
     * @return bool false when it is off in the shop, sent already, or Magento sends it
     */
    public function sendOrder(string $number, ?string $url = null): bool
    {
        $order = $this->table('sales_order')->where('increment_id', $number)->orderByDesc('entity_id')->first(['entity_id', 'store_id', 'state']);
        // an order that is not paid yet gets it after the payment, and a canceled one never
        if (! $order || in_array($order->state, ['pending_payment', 'canceled'], true)) {
            return false;
        }

        return $this->sendOnce('order', $order, fn () => $this->order($number, $url));
    }

    public function sendInvoice(string $number, ?string $url = null): bool
    {
        return $this->sendDocument('invoice', $number, $url);
    }

    public function sendShipment(string $number, ?string $url = null): bool
    {
        return $this->sendDocument('shipment', $number, $url);
    }

    public function sendCreditmemo(string $number, ?string $url = null): bool
    {
        return $this->sendDocument('creditmemo', $number, $url);
    }

    /** The message of a visitor goes to the address in Stores > Configuration > General > Contacts, and "Reply" writes to the visitor */
    public function sendContact(string $name, string $email, string $text, string $phone = '', int|string|null $store = null, ?string $url = null): void
    {
        $storeId = $this->storeId($store);
        [$name, $email, $text, $phone] = array_map(trim(...), [$name, $email, $text, $phone]);
        if (! Settings::make()->isOn('contact/contact/enabled', $storeId)) {
            throw new ModuleException('The contact form is switched off in this shop');
        }
        if ($name === '' || mb_strlen($name) > 255) {
            throw new ModuleException('Write your name');
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ModuleException('The e-mail is wrong');
        }
        if ($text === '' || mb_strlen($text) > 10000) {
            throw new ModuleException('Write a message, up to 10000 letters');
        }
        $settings = Settings::make()->many(['contact/email/recipient_email', 'contact/email/sender_email_identity', 'contact/email/email_template'], $storeId);
        $letter = $this->render((string) $settings['contact/email/email_template'], 'contact', '{{trans "Contact Form"}}', [
            'data' => ['name' => $name, 'email' => $email, 'telephone' => mb_substr($phone, 0, 100), 'comment' => $text],
        ], $storeId, $url);
        $this->send($letter + [
            'from' => $this->sender((string) $settings['contact/email/sender_email_identity'], $storeId), 'reply' => [$email, $name],
        ], [(string) $settings['contact/email/recipient_email'] => '']);
    }

    // inside

    protected function row(string $type, string $number): ?object
    {
        if (! in_array($type, Orders::DOCUMENTS, true)) {
            throw new ModuleException("There is no e-mail about \"{$type}\"");
        }

        return $this->table("sales_{$type}")->where('increment_id', $number)->orderByDesc('entity_id')->first();
    }

    protected function sendDocument(string $type, string $number, ?string $url): bool
    {
        $document = $this->row($type, $number);

        return $document && $this->sendOnce($type, $document, fn () => $this->document($type, $number, $url));
    }

    /** @param object $row of the order or the document. @param \Closure $compose fn (): array the e-mail */
    protected function sendOnce(string $type, object $row, \Closure $compose): bool
    {
        if (! Settings::make()->isOn("sales_email/{$type}/enabled", (int) $row->store_id) || Settings::make()->isOn('sales_email/general/async_sending')) {
            return false;
        }
        // whoever has changed the row sends it
        $mine = fn () => $this->table("sales_{$type}")->where('entity_id', $row->entity_id);
        $isNotSent = fn ($query) => $query->whereNull('email_sent')->orWhere('email_sent', '<>', 1);
        if (! $mine()->where($isNotSent)->update(['email_sent' => 1, 'send_email' => 1])) {
            return false;
        }
        try {
            $email = $compose();
            $this->send($email, [$email['to'] => $email['name']], $email['copies']['bcc'] ?? []);
        } catch (\Throwable $e) {
            $mine()->update(['email_sent' => null]);

            throw $e;
        }
        // the customer has it already: a wrong address of a copy must not send it again
        foreach ($email['copies']['copy'] ?? [] as $address) {
            $this->send($email, [$address => '']);
        }

        return true;
    }

    /** @param array<string, string> $to address => name */
    protected function send(array $email, array $to, array $bcc = []): void
    {
        Container::getInstance()->make('mailer')->html($email['html'], function ($message) use ($email, $to, $bcc) {
            $message->subject($email['subject'])->from($email['from']['email'], $email['from']['name']);
            foreach ($to as $address => $name) {
                $message->to($address, $name);
            }
            $bcc && $message->bcc($bcc);
            isset($email['reply']) && $message->replyTo(...$email['reply']);
        });
    }

    /** @return array{email: string, name: string} one of Stores > Configuration > General > Store Email Addresses */
    protected function sender(string $identity, int $storeId): array
    {
        $from = Settings::make()->many(["trans_email/ident_{$identity}/email", "trans_email/ident_{$identity}/name"], $storeId);

        return ['email' => $from["trans_email/ident_{$identity}/email"], 'name' => $from["trans_email/ident_{$identity}/name"]];
    }

    /** @param string $type order, or invoice, shipment and creditmemo with the row of this document */
    protected function aboutOrder(string $type, object $row, ?string $url, ?object $document = null): array
    {
        $order = Orders::make()->find((int) $row->entity_id, ['items', 'addresses', 'payment']);
        $storeId = (int) $row->store_id;
        $settings = Settings::make()->many([
            "sales_email/{$type}/template", "sales_email/{$type}/guest_template", "sales_email/{$type}/identity", "sales_email/{$type}/copy_to",
            "sales_email/{$type}/copy_method", 'general/locale/code', 'general/locale/timezone',
        ], $storeId);
        $locale = (string) $settings['general/locale/code'];
        $name = $order['name'] !== '' ? $order['name'] : (string) ($order['addresses']['billing']['name'] ?? '');
        $values = [
            'order' => array_filter((array) $row, 'is_scalar'), 'order_id' => $order['id'],
            'order_data' => [
                'customer_name' => $name, 'is_not_virtual' => ! $row->is_virtual, 'email_customer_note' => $row->customer_note_notify ? (string) $row->customer_note : '',
                'frontend_status_label' => $order['status'],
            ],
            'created_at_formatted' => $this->moment((string) $row->created_at, (string) $settings['general/locale/timezone'], $locale),
            'payment_html' => $this->payment((int) $row->entity_id),
            'formattedBillingAddress' => $this->address($order['addresses']['billing']), 'formattedShippingAddress' => $this->address($order['addresses']['shipping']),
        ];
        $shown = $order;
        if ($document) {
            $values += [$type => array_filter((array) $document, 'is_scalar'), "{$type}_id" => (int) $document->entity_id,
                'comment' => $document->customer_note_notify ? (string) $document->customer_note : ''];
            $shown = Orders::make()->$type((string) $document->increment_id) + ['store' => $order['store']];
        }
        $translate = fn (string $text) => $this->translate($text, $locale);
        $letter = $this->render(
            (string) $settings["sales_email/{$type}/".($row->customer_is_guest ? 'guest_template' : 'template')], $document ? 'document' : 'order',
            '{{trans "'.self::SUBJECTS[$type].'" store_name=$store.frontend_name}}', $values, $storeId, $url,
            fn (string $about) => match (true) {
                str_contains($about, 'sales_email_order_shipment_track') => $this->tracks($shown['tracks'] ?? [], $translate),
                (bool) preg_match('/sales_email_order_(\w+_)?items/', $about) => $this->items($shown, $locale, $translate),
                default => '',
            }
        );
        $copies = array_values(array_filter(array_map('trim', explode(',', (string) $settings["sales_email/{$type}/copy_to"]))));

        return [
            'to' => (string) $order['email'], 'name' => $name, 'from' => $this->sender((string) ($settings["sales_email/{$type}/identity"] ?? 'sales'), $storeId),
            'copies' => $copies ? [$settings["sales_email/{$type}/copy_method"] === 'copy' ? 'copy' : 'bcc' => $copies] : [],
        ] + $letter;
    }

    /**
     * @param string $chosen the template in the settings: an ID from the admin panel, or the name of the usual one, which is $file here
     * @param \Closure|null $layout fn (string $about): string for {{layout handle="..."}}
     * @return array{subject: string, html: string}
     */
    protected function render(string $chosen, string $file, string $subject, array $values, int $storeId, ?string $url, ?\Closure $layout = null): array
    {
        $settings = Settings::make()->many([
            'general/store_information/name', 'general/store_information/phone', 'general/store_information/hours', 'general/locale/code',
            'trans_email/ident_support/email', 'web/secure/base_url', 'web/unsecure/base_url',
        ], $storeId);
        $url = rtrim($url ?? $settings['web/secure/base_url'] ?? $settings['web/unsecure/base_url'] ?? '', '/');
        $translate = fn (string $text) => $this->translate($text, (string) $settings['general/locale/code']);
        $store = $settings['general/store_information/name'] ?: $this->table('store')->where('store_id', $storeId)->value('name');
        $chosen = $this->template($chosen) ?? ['text' => $this->file($file), 'subject' => $subject, 'styles' => ''];
        $values += [
            'store' => ['frontend_name' => $store, 'name' => $store], 'logo_alt' => $store, 'template_styles' => $chosen['styles'],
            'store_phone' => $settings['general/store_information/phone'], 'store_hours' => $settings['general/store_information/hours'],
            'store_email' => $settings['trans_email/ident_support/email'],
        ];
        $depth = 0;
        $template = null;
        $template = new Template($values, fn (string $path) => $url.'/'.ltrim($path, '/'), $translate, function (string $name, string $rest, string $whole) use (&$template, &$depth, $storeId, $layout) {
            if ($name === 'template') {
                $which = preg_match('/config_path\s*=\s*["\']design\/email\/(header|footer)_template["\']/', $rest, $found) ? $found[1] : null;
                if (! $which || $depth > 3) {
                    return '';
                }
                $depth++;
                $text = $this->template((string) Settings::make()->get("design/email/{$which}_template", '', $storeId))['text'] ?? $this->file($which);
                $result = $template->render($text);
                $depth--;

                return $result;
            }

            return match (true) {
                $name === 'layout' => $layout ? $layout($rest) : '',
                // the files with styles are in the theme of Magento, here is a short one
                $name === 'css' => $this->file('styles'),
                $name === 'inlinecss' => '',
                // media, blocks, variables and settings are the same as in the texts of the pages
                default => Content::make()->html($whole, $storeId),
            };
        });

        return [
            // a header has no HTML and only one line
            'subject' => trim(preg_replace('/\s+/', ' ', html_entity_decode($template->render($chosen['subject']), ENT_QUOTES))),
            'html' => $template->render($chosen['text']),
        ];
    }

    /** @param array $tracks of a shipment */
    protected function tracks(array $tracks, \Closure $translate): string
    {
        $rows = implode('', array_map(fn ($track) => '<tr><td>'.htmlspecialchars((string) $track['title']).'</td><td>'.htmlspecialchars((string) $track['number']).'</td></tr>', $tracks));

        return $rows === '' ? '' : '<table class="shipment-track"><thead><tr><th>'.htmlspecialchars($translate('Shipped By')).'</th><th>'
            .htmlspecialchars($translate('Tracking Number'))."</th></tr></thead><tbody>{$rows}</tbody></table>";
    }

    /** A template that is made in the admin panel; the usual ones have a name in the place of an ID */
    protected function template(string $id): ?array
    {
        $row = ctype_digit($id) ? $this->table('email_template')->where('template_id', $id)->first() : null;

        return $row ? ['text' => (string) $row->template_text, 'subject' => (string) $row->template_subject, 'styles' => (string) $row->template_styles] : null;
    }

    protected function file(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__)."/Email/{$name}.html");
    }

    /** A text can be translated in lang/ of the application */
    protected function translate(string $text, string $locale): string
    {
        $application = Container::getInstance();
        $words = $application->bound('translator') ? $application->make('translator')->get($text, [], substr($locale, 0, 2)) : $text;

        return is_string($words) ? $words : $text;
    }

    protected function moment(string $time, string $zone, string $locale): string
    {
        $moment = new \DateTimeImmutable($time, new \DateTimeZone('UTC'));

        return class_exists(\IntlDateFormatter::class)
            ? (string) (new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::MEDIUM, $zone))->format($moment)
            : $moment->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i');
    }

    protected function address(?array $address): string
    {
        if (! $address) {
            return '';
        }
        $lines = [$address['name'], $address['street'], trim(implode(', ', array_filter([$address['city'], $address['region'], $address['postcode']]))),
            $address['country'], $address['phone'] ? "T: {$address['phone']}" : ''];

        return nl2br(htmlspecialchars(implode("\n", array_filter(array_map('strval', $lines), fn ($line) => $line !== ''))));
    }

    protected function payment(int $order): string
    {
        $row = $this->table('sales_order_payment')->where('parent_id', $order)->first(['method', 'additional_information']);
        $about = json_decode((string) $row?->additional_information, true) ?: [];
        $texts = array_filter([$about['account'] ?? null, $about['instructions'] ?? null, $about['payable_to'] ?? null, $about['mailing_address'] ?? null]);

        return '<p><strong>'.htmlspecialchars((string) ($about['method_title'] ?? $row?->method)).'</strong></p>'
            .implode('', array_map(fn ($text) => '<p>'.nl2br(htmlspecialchars((string) $text)).'</p>', $texts));
    }

    protected function items(array $order, string $locale, \Closure $translate): string
    {
        $words = fn (string $text) => htmlspecialchars($translate($text));
        // a shipment has no prices
        $hasPrices = isset($order['currency']);
        $sum = fn (float $value) => htmlspecialchars(Currencies::make()->format($value, (string) $order['currency'], $locale));
        $isInside = Taxes::make()->isInside($order['store']);
        $rows = '';
        foreach ($order['items'] as $item) {
            $options = '';
            foreach ($item['choice'] as $label => $value) {
                $options .= '<div class="option">'.htmlspecialchars((string) $label).': '.nl2br(htmlspecialchars((string) $value)).'</div>';
            }
            $rows .= '<tr><td class="item-info"><p class="product-name">'.htmlspecialchars((string) $item['name']).'</p><p class="sku">'.$words('SKU').': '.htmlspecialchars((string) $item['sku'])
                ."</p>{$options}</td><td class=\"item-qty\">{$item['qty']}</td>".($hasPrices ? '<td class="item-price">'.$sum($item[$isInside ? 'total_with_tax' : 'total']).'</td>' : '').'</tr>';
        }
        $sums = $isInside
            ? ['subtotal_with_tax' => 'Subtotal', 'discount' => 'Discount', 'shipping_with_tax' => 'Shipping', 'grand_total' => 'Total', 'tax' => 'Including tax']
            : ['subtotal' => 'Subtotal', 'discount' => 'Discount', 'shipping' => 'Shipping', 'tax' => 'Tax', 'grand_total' => 'Total'];
        $totals = '';
        foreach ($hasPrices ? $sums : [] as $field => $label) {
            if ($order[$field] || str_starts_with($field, 'subtotal') || $field === 'grand_total') {
                $totals .= "<tr class=\"{$field}\"><th colspan=\"2\">{$words($label)}</th><td class=\"item-price\">{$sum($order[$field])}</td></tr>";
            }
        }

        return "<table class=\"email-items\"><thead><tr><th class=\"item-info\">{$words('Items')}</th><th class=\"item-qty\">{$words('Qty')}</th>".($hasPrices ? "<th class=\"item-price\">{$words('Price')}</th>" : '').'</tr></thead>'
            ."<tbody>{$rows}</tbody><tfoot class=\"order-totals\">{$totals}</tfoot></table>";
    }
}
