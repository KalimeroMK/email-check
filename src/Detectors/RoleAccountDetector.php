<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Detectors;

/**
 * Detects role accounts: addresses that belong to a function (info@, support@)
 * and not to one person.
 */
class RoleAccountDetector
{
    private const ROLE_NAMES = [
        'abuse', 'accounting', 'accounts', 'admin', 'administrator', 'admissions', 'advertising',
        'appointments', 'billing', 'booking', 'bookings', 'business', 'careers', 'comments',
        'communications', 'compliance', 'concierge', 'contact', 'contactus', 'contato', 'contacto',
        'customercare', 'customerservice', 'customersupport', 'demo', 'dev', 'devnull', 'dns',
        'editor', 'enquiries', 'enquiry', 'events', 'feedback', 'finance', 'frontdesk', 'ftp',
        'general', 'gm', 'hello', 'help', 'helpdesk', 'hi', 'hostmaster', 'hr', 'info',
        'information', 'inquiries', 'inquiry', 'investors', 'invoices', 'it', 'jobs', 'legal',
        'list', 'mail', 'mailer-daemon', 'manager', 'marketing', 'media', 'membership', 'news',
        'newsletter', 'no-reply', 'noc', 'noreply', 'office', 'orders', 'partners', 'payments',
        'postmaster', 'pr', 'press', 'privacy', 'realestate', 'reception', 'recruiting',
        'recruitment', 'registrar', 'reservations', 'root', 'sales', 'security', 'service',
        'services', 'shop', 'spam', 'subscribe', 'support', 'sysadmin', 'team', 'tech',
        'techsupport', 'unsubscribe', 'usenet', 'uucp', 'webmaster', 'welcome', 'www',
    ];

    /** @var array<string, true> */
    private array $index;

    /**
     * @param array<int, string> $extraRoleNames
     */
    public function __construct(array $extraRoleNames = [])
    {
        $this->index = array_fill_keys(
            array_map('strtolower', array_merge(self::ROLE_NAMES, $extraRoleNames)),
            true
        );
    }

    public function isRoleAccount(string $email): bool
    {
        $atPos = strrpos($email, '@');
        $local = strtolower($atPos === false ? $email : substr($email, 0, $atPos));

        // "info+shop@" is delivered to "info@"
        $plusPos = strpos($local, '+');
        if ($plusPos !== false) {
            $local = substr($local, 0, $plusPos);
        }

        return isset($this->index[$local]);
    }
}
