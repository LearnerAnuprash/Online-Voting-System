<?php
namespace Matdan;

defined('ABSPATH') || exit;

final class Mailer
{
    public static function hooks(): void
    {
        add_action('phpmailer_init', static function ($mail): void {
            if (!$host = getenv('MATDAN_SMTP_HOST')) {
                return;
            }
            $mail->isSMTP();
            $mail->Host = $host;
            $mail->Port = (int) (getenv('MATDAN_SMTP_PORT') ?: 25);
            if ($user = getenv('MATDAN_SMTP_USER')) {
                $mail->SMTPAuth = true;
                $mail->Username = $user;
                $mail->Password = (string) getenv('MATDAN_SMTP_PASS');
                $mail->SMTPSecure = $mail->Port === 465 ? 'ssl' : 'tls';
            }
        });
        if ($from = getenv('MATDAN_MAIL_FROM')) {
            add_filter('wp_mail_from', static fn (): string => $from);
            add_filter('wp_mail_from_name', static fn (): string => (string) Settings::get('portal'));
        }
    }

    public static function code(string $email, string $code): void
    {
        $body = mt('Your verification code is: %s', $code) . "\n\n"
            . mt('It is valid for 10 minutes. Never share it with anyone, including election staff.');
        if (!wp_mail($email, mt('Your verification code'), $body)) {
            throw new Problem(mt('The e-mail could not be sent. Please try again later.'), 503, 'mail');
        }
    }

    public static function status(object $voter, string $status, string $note): void
    {
        $user = get_userdata((int) $voter->user_id);
        $text = [
            'approved' => ['Your voter registration is approved', 'Your documents were verified. You can now sign in and vote in open elections.'],
            'rejected' => ['Your voter registration needs correction', 'Please sign in, read the reason below and submit your documents again.'],
            'suspended' => ['Your voter account is suspended', 'You cannot vote until the election office restores your account.'],
        ][$status] ?? null;
        if ($user && $text) {
            wp_mail($user->user_email, $text[0], $text[1] . ($note !== '' ? "\n\n" . $note : '') . "\n\n" . home_url('/'));
        }
    }
}
