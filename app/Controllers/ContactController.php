<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Lang;
use App\Core\Mailer;
use App\Core\RateLimiter;
use App\Core\Router;
use App\Core\Security;
use Throwable;

/** Verwerkt het contactformulier. */
final class ContactController
{
    public const SUBJECTS = ['general', 'assignment', 'print', 'workshop'];

    public function __construct(private Router $router, private PageController $pages)
    {
    }

    /**
     * @param array<string, mixed> $post
     * @return array{status: int, body?: string, location?: string}
     */
    public function submit(string $lang, array $post): array
    {
        Lang::setCurrent($lang);

        $subject = (string)($post['subject'] ?? '');
        $values = [
            'name' => $this->line($post['name'] ?? ''),
            'email' => $this->line($post['email'] ?? ''),
            'subject' => in_array($subject, self::SUBJECTS, true) ? $subject : '',
            'message' => trim((string)($post['message'] ?? '')),
        ];

        $contactUrl = $this->router->url('contact', $lang);
        $sentUrl = $contactUrl . '?' . Lang::get('contact_form.sent_param', $lang) . '=1';

        // Verborgen veld: alleen robots vullen het in. Doen alsof het gelukt is.
        if (trim((string)($post['website'] ?? '')) !== '') {
            return ['status' => 303, 'location' => $sentUrl];
        }

        $errors = [];
        if (!Security::validToken((string)($post['ft'] ?? ''))) {
            $errors['form'] = t('contact_form.err_token');
        }
        if ($values['name'] === '' || mb_strlen($values['name']) > 100) {
            $errors['name'] = t('contact_form.err_name');
        }
        if (strlen($values['email']) > 190 || !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = t('contact_form.err_email');
        }
        $length = mb_strlen($values['message']);
        if ($length < 10 || $length > 5000) {
            $errors['message'] = t('contact_form.err_message');
        }
        if ($errors === [] && RateLimiter::tooMany('contact', 5, 3600)) {
            $errors['form'] = t('contact_form.err_rate');
        }
        if ($errors !== []) {
            return $this->failure($lang, $values, $errors, 422);
        }

        $mail = (array)Config::get('mail', []);
        $transport = (string)($mail['transport'] ?? 'log');
        $to = (string)($mail['to'] ?? '');
        $from = (string)($mail['from'] ?? '');
        if ($transport === 'log') {
            $to = $to !== '' ? $to : 'website@example.invalid';
            $from = $from !== '' ? $from : 'website@example.invalid';
        }

        $subjectLabel = $values['subject'] !== ''
            ? Lang::get('contact_form.subjects.' . $values['subject'], 'nl')
            : '-';
        $body = "Nieuw bericht via het contactformulier van de website.\n\n"
            . 'Naam: ' . $values['name'] . "\n"
            . 'E-mail: ' . $values['email'] . "\n"
            . 'Onderwerp: ' . $subjectLabel . "\n"
            . 'Taal van de pagina: ' . $lang . "\n\n"
            . "Bericht:\n" . $values['message'] . "\n";

        try {
            Mailer::send([
                'to' => $to,
                'from' => $from,
                'from_name' => (string)($mail['from_name'] ?? ''),
                'reply_to' => $values['email'],
                'reply_name' => $values['name'],
                'subject' => 'Contactformulier website: ' . $values['name'],
                'body' => $body,
            ], $mail);
        } catch (Throwable $e) {
            error_log('Contactformulier: ' . $e->getMessage());
            return $this->failure($lang, $values, ['form' => t('contact_form.err_send')], 500);
        }

        RateLimiter::hit('contact');
        return ['status' => 303, 'location' => $sentUrl];
    }

    private function line(mixed $value): string
    {
        return trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$value));
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     * @return array{status: int, body: string}
     */
    private function failure(string $lang, array $values, array $errors, int $status): array
    {
        return [
            'status' => $status,
            'body' => $this->pages->show('contact', $lang, [
                'form' => ['values' => $values, 'errors' => $errors, 'sent' => false],
            ]),
        ];
    }
}
