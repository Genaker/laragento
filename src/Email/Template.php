<?php

namespace Laragento\Email;

use Closure;

/**
 * The language of the e-mails of Magento: {{var order.increment_id}}, {{trans "Hello, %name" name=$order_data.customer_name}},
 * {{depend phone}}...{{/depend}}, {{if phone}}...{{else}}...{{/if}}. What it does not know goes to $other.
 *
 * What comes from a customer is only printed: it is never read as a template, and it is safe for HTML also after "|raw" in {{trans}}.
 */
class Template
{
    /**
     * @param array $values 'order' => ['increment_id' => ...] for {{var order.increment_id}}; HTML is only for {{var name|raw}}
     * @param Closure $url fn (string $path): string for {{store url="..."}} and $this.getUrl(...)
     * @param Closure $translate fn (string $text): string
     * @param Closure $other fn (string $name, string $rest, string $whole): string for the other directives
     */
    public function __construct(private array $values, private Closure $url, private Closure $translate, private Closure $other) {}

    public function render(string $text): string
    {
        $pieces = preg_split('/\{\{(.*?)\}\}/s', preg_replace('/<!--@.*?@-->/s', '', $text), -1, PREG_SPLIT_DELIM_CAPTURE);
        $result = '';
        // what is open now: is it shown, and is the condition itself true
        $open = [];
        foreach ($pieces as $number => $piece) {
            $isShown = ! in_array(false, array_column($open, 'shown'), true);
            // the odd ones are what is between {{ and }}
            if ($number % 2 === 0) {
                $result .= $isShown ? $piece : '';
                continue;
            }
            [$name, $rest] = array_pad(preg_split('/\s+/', trim($piece), 2), 2, '');
            if ($name === 'if' || $name === 'depend') {
                $open[] = ['name' => $name, 'shown' => (bool) $this->value($rest)];
            } elseif ($name === 'else' && $open && end($open)['name'] === 'if') {
                $last = array_key_last($open);
                $open[$last]['shown'] = ! $open[$last]['shown'];
            } elseif ($name === '/if' || $name === '/depend') {
                array_pop($open);
            } elseif ($isShown) {
                $result .= match ($name) {
                    'var' => $this->variable($rest),
                    'trans' => $this->words($rest),
                    'store' => htmlspecialchars(($this->url)(preg_match('/(?:direct_)?url\s*=\s*["\']([^"\']*)["\']/', $rest, $found) ? $found[1] : '')),
                    default => ($this->other)($name, $rest, '{{'.$piece.'}}'),
                };
            }
        }

        return $result;
    }

    private function variable(string $text): string
    {
        $filters = array_map('trim', explode('|', $text));
        $value = $this->value(array_shift($filters));
        $value = is_scalar($value) ? (string) $value : '';
        $value = in_array('raw', $filters, true) ? $value : htmlspecialchars($value);

        return in_array('nl2br', $filters, true) ? nl2br($value) : $value;
    }

    /** "Your order %number" number=$order.increment_id |raw */
    private function words(string $text): string
    {
        if (! preg_match('/^"((?:[^"\\\\]|\\\\.)*)"|^\'((?:[^\'\\\\]|\\\\.)*)\'/s', $text, $found)) {
            return '';
        }
        $words = ($this->translate)(stripslashes($found[2] ?? $found[1]));
        $rest = substr($text, strlen($found[0]));
        $isRaw = (bool) preg_match('/\|\s*raw\s*$/', $rest);
        preg_match_all('/(\w+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|(\$this\.getUrl\([^)]*\)|\$[\w.]+))/', $rest, $parameters, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $places = [];
        foreach ($parameters as $one) {
            $places['%'.$one[1]] = htmlspecialchars($one[2] ?? $one[3] ?? $this->variable(($one[4] ?? '').'|raw'));
        }

        return strtr($isRaw ? $words : htmlspecialchars($words), $places);
    }

    /** order.increment_id, $order.increment_id, $this.getUrl($store,'customer/account/') */
    private function value(string $path): mixed
    {
        $path = ltrim(trim($path), '$');
        if (preg_match('/^this\.getUrl\([^\'"]*[\'"]([^\'"]*)[\'"]/', $path, $found)) {
            return ($this->url)($found[1]);
        }
        $value = $this->values;
        foreach (explode('.', $path) as $name) {
            // order.getIncrementId() is an older way
            $name = preg_match('/^get(\w+)\(\)$/', $name, $found) ? strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $found[1])) : $name;
            if (! is_array($value) || ! array_key_exists($name, $value)) {
                return null;
            }
            $value = $value[$name];
        }

        return $value;
    }
}
