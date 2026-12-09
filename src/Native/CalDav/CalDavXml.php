<?php

namespace Goldnead\StatamicBooking\Native\CalDav;

use DOMDocument;
use DOMElement;
use RuntimeException;

/**
 * Reads the `DAV:multistatus` answer of a PROPFIND or REPORT (RFC 4918 section 13 and 14.16,
 * https://www.rfc-editor.org/rfc/rfc4918#section-14.16).
 *
 * Only properties inside a `propstat` with a 2xx status count: the others are the server saying "not found"
 * for a property it does not have. Property names are looked up by namespace, never by prefix, because
 * servers choose their own prefixes (`D:`, `d:`, `C:`, `cs:`).
 *
 * The body comes from a server the host entered, but it is still parsed defensively: a document type
 * declaration is refused (no entity expansion), nothing is fetched from the network.
 */
class CalDavXml
{
    public const DAV = 'DAV:';

    public const CALDAV = 'urn:ietf:params:xml:ns:caldav';

    /** Calendar Server extension (`getctag`): https://github.com/apple/ccs-calendarserver/blob/master/doc/Extensions/caldav-ctag.txt */
    public const CS = 'http://calendarserver.org/ns/';

    /**
     * @return list<array{href: string, props: array<string, DOMElement>}>
     */
    public static function multistatus(string $xml): array
    {
        if (preg_match('/<!(?:DOCTYPE|ENTITY)/i', $xml) === 1) {
            throw new RuntimeException('Unexpected document type declaration.');
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOBLANKS);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        // The regex above only sees the raw bytes (UTF-16 slips through); the parsed document does not lie.
        if ($loaded && $document->doctype !== null) {
            throw new RuntimeException('Unexpected document type declaration.');
        }

        $root = $document->documentElement;
        if (! $loaded || $root === null || $root->namespaceURI !== self::DAV || $root->localName !== 'multistatus') {
            throw new RuntimeException('Not a multistatus document.');
        }

        $responses = [];
        foreach (self::children($root, self::DAV, 'response') as $response) {
            $href = self::children($response, self::DAV, 'href')[0] ?? null;
            if ($href === null) {
                continue;
            }

            $props = [];
            foreach (self::children($response, self::DAV, 'propstat') as $propstat) {
                $status = self::children($propstat, self::DAV, 'status')[0] ?? null;
                if ($status === null || preg_match('~^HTTP/\S+\s+2\d\d~', trim($status->textContent)) !== 1) {
                    continue;
                }

                foreach (self::children($propstat, self::DAV, 'prop') as $prop) {
                    foreach ($prop->childNodes as $child) {
                        if ($child instanceof DOMElement) {
                            $props['{'.$child->namespaceURI.'}'.$child->localName] = $child;
                        }
                    }
                }
            }

            $responses[] = ['href' => trim($href->textContent), 'props' => $props];
        }

        return $responses;
    }

    /** @return list<DOMElement> */
    public static function children(DOMElement $parent, string $namespace, string $name): array
    {
        $found = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === $namespace && $child->localName === $name) {
                $found[] = $child;
            }
        }

        return $found;
    }

    /** The `DAV:href` values inside a property such as `current-user-principal` or `calendar-home-set`. */
    public static function hrefs(?DOMElement $property): array
    {
        if ($property === null) {
            return [];
        }

        return array_map(fn (DOMElement $href) => trim($href->textContent), self::children($property, self::DAV, 'href'));
    }

    public static function text(?DOMElement $property): ?string
    {
        $text = $property === null ? '' : trim($property->textContent);

        return $text === '' ? null : $text;
    }
}
