<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Detectors;

/**
 * Detects domains of free mailbox providers (webmail and consumer ISP mail),
 * where anyone can open an address.
 */
class FreeProviderDetector
{
    private const FREE_DOMAINS = [
        // Google
        'gmail.com', 'googlemail.com',
        // Microsoft
        'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'passport.com', 'windowslive.com',
        'hotmail.co.uk', 'hotmail.fr', 'hotmail.de', 'hotmail.it', 'hotmail.es', 'hotmail.ca',
        'live.co.uk', 'live.fr', 'live.de', 'live.it', 'live.nl', 'live.ca', 'live.com.au',
        'outlook.fr', 'outlook.de', 'outlook.it', 'outlook.es', 'outlook.co.uk', 'outlook.com.au',
        // Yahoo and AOL
        'yahoo.com', 'ymail.com', 'rocketmail.com', 'yahoo.co.uk', 'yahoo.fr', 'yahoo.de',
        'yahoo.it', 'yahoo.es', 'yahoo.ca', 'yahoo.com.au', 'yahoo.com.br', 'yahoo.co.in',
        'yahoo.co.jp', 'yahoo.com.mx', 'yahoo.com.ar', 'aol.com', 'aim.com', 'aol.co.uk',
        // Apple
        'icloud.com', 'me.com', 'mac.com',
        // US consumer ISPs
        'att.net', 'sbcglobal.net', 'bellsouth.net', 'comcast.net', 'verizon.net', 'cox.net',
        'charter.net', 'earthlink.net', 'netcom.com', 'ix.netcom.com', 'juno.com', 'netzero.net',
        'optonline.net', 'roadrunner.com', 'rr.com', 'frontier.com', 'frontiernet.net',
        'windstream.net', 'centurylink.net', 'embarqmail.com', 'q.com', 'mindspring.com',
        // Europe
        'gmx.com', 'gmx.net', 'gmx.de', 'gmx.at', 'gmx.ch', 'web.de', 't-online.de', 'freenet.de',
        'mail.com', 'email.com', 'orange.fr', 'wanadoo.fr', 'free.fr', 'laposte.net', 'sfr.fr',
        'libero.it', 'virgilio.it', 'tiscali.it', 'alice.it', 'tin.it', 'btinternet.com',
        'sky.com', 'talktalk.net', 'virginmedia.com', 'ntlworld.com', 'blueyonder.co.uk',
        'seznam.cz', 'wp.pl', 'o2.pl', 'interia.pl', 'onet.pl', 'abv.bg', 'ukr.net',
        // Privacy mail
        'proton.me', 'protonmail.com', 'pm.me', 'tutanota.com', 'tuta.io', 'fastmail.com',
        'hushmail.com', 'zoho.com', 'zohomail.com',
        // Russia and Asia
        'mail.ru', 'bk.ru', 'inbox.ru', 'list.ru', 'yandex.ru', 'yandex.com', 'ya.ru',
        'rambler.ru', 'qq.com', '163.com', '126.com', 'sina.com', 'naver.com', 'daum.net',
        'hanmail.net', 'rediffmail.com',
        // Latin America
        'uol.com.br', 'bol.com.br', 'terra.com.br', 'ig.com.br',
    ];

    /** @var array<string, true> */
    private array $index;

    /**
     * @param array<int, string> $extraDomains
     */
    public function __construct(array $extraDomains = [])
    {
        $this->index = array_fill_keys(
            array_map('strtolower', array_merge(self::FREE_DOMAINS, $extraDomains)),
            true
        );
    }

    public function isFreeProvider(string $email): bool
    {
        $atPos = strrpos($email, '@');
        $domain = strtolower(rtrim($atPos === false ? $email : substr($email, $atPos + 1), '.'));

        return isset($this->index[$domain]);
    }
}
