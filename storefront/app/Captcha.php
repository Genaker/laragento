<?php

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laragento\Modules\ModuleException;

/** "I am not a robot" of Google or Cloudflare, see config/captcha.php. In a template <x-captcha form="contact" />, on the route ->middleware('captcha:contact') */
class Captcha
{
    /** @return array|null the service for this form, null when nothing is checked */
    public function service(string $form): ?array
    {
        if (! in_array($form, config('captcha.forms'), true)) {
            return null;
        }
        $services = array_filter(config('captcha.services'), fn (array $one) => $one['key'] && $one['secret']);
        $wanted = config('captcha.use');

        return $wanted ? $services[$wanted] ?? null : (array_values($services)[0] ?? null);
    }

    public function check(string $form, Request $request): void
    {
        $service = $this->service($form);
        if (! $service) {
            return;
        }
        $answer = $request->input($service['field']);
        if (! is_string($answer) || $answer === '') {
            throw new ModuleException('Confirm that you are not a robot');
        }
        try {
            $isRight = Http::asForm()->timeout(5)->post($service['check'], ['secret' => $service['secret'], 'response' => $answer, 'remoteip' => $request->ip()])
                ->throw()->json('success') === true;
        } catch (\Throwable $e) {
            report($e);

            throw new ModuleException('The check against robots does not answer now. Try again in a minute');
        }
        if (! $isRight) {
            throw new ModuleException('Confirm that you are not a robot');
        }
    }
}
