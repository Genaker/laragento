<?php

namespace Laragento\Modules;

use Illuminate\Container\Container;
use Laragento\Email\Template;

/**
 * The e-mail about a new order, with the settings of Stores > Configuration > Sales > Sales Emails: is it on, who sends it, who gets
 * a copy. When a template of Marketing > Email Templates is chosen there, it is used; otherwise the usual one from here.
 *
 *   Emails::make()->sendOrder('000000123');   // with the mail of Laravel, only once for an order
 *   Emails::make()->order('000000123');       // the subject, the HTML and the addresses, to send it in your own way
 *
 * With "Asynchronous sending" Magento sends the e-mails itself, and then sendOrder() does nothing.
 */
class Emails extends Module
{
    /**
     * @param string|null $url the address of your site for the links; without it the one of Magento
     * @return array|null ['to', 'name', 'from' => ['email', 'name'], 'copies' => ['bcc' or 'copy' => e-mails], 'subject', 'html']; null without such an order
     */
    public function order(string $number, ?string $url = null): ?array
    {
        $row = $this->table('sales_order')->where('increment_id', $number)->orderByDesc('entity_id')->first();
        if (! $row) {
            return null;
        }
        $order = Orders::make()->find((int) $row->entity_id, ['items', 'addresses', 'payment']);
        $storeId = (int) $row->store_id;
        $settings = Settings::make()->many([
            'sales_email/order/template', 'sales_email/order/guest_template', 'sales_email/order/identity', 'sales_email/order/copy_to', 'sales_email/order/copy_method',
            'general/store_information/name', 'general/store_information/phone', 'general/store_information/hours', 'general/locale/code', 'general/locale/timezone',
            'trans_email/ident_support/email', 'web/secure/base_url', 'web/unsecure/base_url',
        ], $storeId);
        $url = rtrim($url ?? $settings['web/secure/base_url'] ?? $settings['web/unsecure/base_url'] ?? '', '/');
        $locale = (string) $settings['general/locale/code'];
        $translate = fn (string $text) => $this->translate($text, $locale);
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
            'store' => ['frontend_name' => $settings['general/store_information/name'] ?: $this->table('store')->where('store_id', $storeId)->value('name')],
            'store_phone' => $settings['general/store_information/phone'], 'store_hours' => $settings['general/store_information/hours'],
            'store_email' => $settings['trans_email/ident_support/email'],
        ];
        $values['store']['name'] = $values['logo_alt'] = $values['store']['frontend_name'];
        $chosen = $this->template((string) $settings[$row->customer_is_guest ? 'sales_email/order/guest_template' : 'sales_email/order/template'])
            ?? ['text' => $this->file('order'), 'subject' => '{{trans "Your %store_name order confirmation" store_name=$store.frontend_name}}', 'styles' => ''];
        $values['template_styles'] = $chosen['styles'];
        $depth = 0;
        $template = null;
        $template = new Template($values, fn (string $path) => $url.'/'.ltrim($path, '/'), $translate, function (string $name, string $rest, string $whole) use (&$template, &$depth, $order, $storeId, $locale, $translate) {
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
                $name === 'layout' && str_contains($rest, 'sales_email_order_items') => $this->items($order, $locale, $translate),
                // the files with styles are in the theme of Magento, here is a short one
                $name === 'css' => $this->file('styles'),
                in_array($name, ['layout', 'inlinecss', 'template'], true) => '',
                // media, blocks, variables and settings are the same as in the texts of the pages
                default => Content::make()->html($whole, $storeId),
            };
        });
        $identity = (string) ($settings['sales_email/order/identity'] ?? 'sales');
        $from = Settings::make()->many(["trans_email/ident_{$identity}/email", "trans_email/ident_{$identity}/name"], $storeId);
        $copies = array_values(array_filter(array_map('trim', explode(',', (string) $settings['sales_email/order/copy_to']))));

        return [
            'to' => (string) $order['email'], 'name' => $name, 'from' => ['email' => $from["trans_email/ident_{$identity}/email"], 'name' => $from["trans_email/ident_{$identity}/name"]],
            'copies' => $copies ? [$settings['sales_email/order/copy_method'] === 'copy' ? 'copy' : 'bcc' => $copies] : [],
            // a header has no HTML and only one line
            'subject' => trim(preg_replace('/\s+/', ' ', html_entity_decode($template->render($chosen['subject']), ENT_QUOTES))),
            'html' => $template->render($chosen['text']),
        ];
    }

    /**
     * Sends it with the mail of Laravel. An order gets it once, whoever asks and how many times
     *
     * @return bool false when it is off in the shop, sent already, or Magento sends it
     */
    public function sendOrder(string $number, ?string $url = null): bool
    {
        $orders = fn () => $this->table('sales_order')->where('increment_id', $number);
        $order = $orders()->orderByDesc('entity_id')->first(['entity_id', 'store_id', 'state']);
        // an order that is not paid yet gets it after the payment, and a canceled one never
        if (! $order || in_array($order->state, ['pending_payment', 'canceled'], true) || ! Settings::make()->isOn('sales_email/order/enabled', (int) $order->store_id) || Settings::make()->isOn('sales_email/general/async_sending')) {
            return false;
        }
        // whoever has changed the row sends it
        $isNotSent = fn ($query) => $query->whereNull('email_sent')->orWhere('email_sent', '<>', 1);
        if (! $orders()->where('entity_id', $order->entity_id)->where($isNotSent)->update(['email_sent' => 1, 'send_email' => 1])) {
            return false;
        }
        try {
            $email = $this->order($number, $url);
            $mailer = Container::getInstance()->make('mailer');
            $compose = fn (array $to, array $bcc = []) => $mailer->html($email['html'], function ($message) use ($email, $to, $bcc) {
                $message->subject($email['subject'])->from($email['from']['email'], $email['from']['name']);
                foreach ($to as $address => $name) {
                    $message->to($address, $name);
                }
                $bcc && $message->bcc($bcc);
            });
            $compose([$email['to'] => $email['name']], $email['copies']['bcc'] ?? []);
        } catch (\Throwable $e) {
            $orders()->where('entity_id', $order->entity_id)->update(['email_sent' => null]);

            throw $e;
        }
        // the customer has it already: a wrong address of a copy must not send it again
        foreach ($email['copies']['copy'] ?? [] as $address) {
            $compose([$address => '']);
        }

        return true;
    }

    // inside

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
        $sum = fn (float $value) => htmlspecialchars(Currencies::make()->format($value, (string) $order['currency'], $locale));
        $isInside = Taxes::make()->isInside($order['store']);
        $rows = '';
        foreach ($order['items'] as $item) {
            $options = '';
            foreach ($item['choice'] as $label => $value) {
                $options .= '<div class="option">'.htmlspecialchars((string) $label).': '.nl2br(htmlspecialchars((string) $value)).'</div>';
            }
            $rows .= '<tr><td class="item-info"><p class="product-name">'.htmlspecialchars((string) $item['name']).'</p><p class="sku">'.$words('SKU').': '.htmlspecialchars((string) $item['sku'])
                ."</p>{$options}</td><td class=\"item-qty\">{$item['qty']}</td><td class=\"item-price\">".$sum($item[$isInside ? 'total_with_tax' : 'total']).'</td></tr>';
        }
        $sums = $isInside
            ? ['subtotal_with_tax' => 'Subtotal', 'discount' => 'Discount', 'shipping_with_tax' => 'Shipping', 'grand_total' => 'Total', 'tax' => 'Including tax']
            : ['subtotal' => 'Subtotal', 'discount' => 'Discount', 'shipping' => 'Shipping', 'tax' => 'Tax', 'grand_total' => 'Total'];
        $totals = '';
        foreach ($sums as $field => $label) {
            if ($order[$field] || str_starts_with($field, 'subtotal') || $field === 'grand_total') {
                $totals .= "<tr class=\"{$field}\"><th colspan=\"2\">{$words($label)}</th><td class=\"item-price\">{$sum($order[$field])}</td></tr>";
            }
        }

        return "<table class=\"email-items\"><thead><tr><th class=\"item-info\">{$words('Items')}</th><th class=\"item-qty\">{$words('Qty')}</th><th class=\"item-price\">{$words('Price')}</th></tr></thead>"
            ."<tbody>{$rows}</tbody><tfoot class=\"order-totals\">{$totals}</tfoot></table>";
    }
}
