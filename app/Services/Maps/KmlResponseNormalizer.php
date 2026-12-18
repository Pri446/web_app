<?php

namespace App\Services\Maps;

final class KmlResponseNormalizer
{
    public static function normalize(string $body): string
    {
        // GeoServer's prefixed root is valid KML, but some importers require <kml>.
        if (!preg_match('~\A(?:\xEF\xBB\xBF)?\s*(?:<\?xml\s+[^?]*\?>\s*)?(<kml:kml(?=\s|>)[^>]*>)~', $body, $matches)) {
            return $body;
        }

        $root = $matches[1];
        if (!preg_match('~\sxmlns:kml=(["\x27])http://www\.opengis\.net/kml/2\.2\1~', $root)
            || preg_match('~\sxmlns\s*=~', $root)) {
            return $body;
        }

        $body = preg_replace(
            '~<kml:kml(?=\s|>)~',
            '<kml:kml xmlns="http://www.opengis.net/kml/2.2"',
            $body,
            1
        ) ?? $body;

        return preg_replace(
            '~(?:<!--.*?-->|<!\[CDATA\[.*?\]\]>|<\?.*?\?>)(*SKIP)(*F)|(<\/?)kml:~s',
            '$1',
            $body
        ) ?? $body;
    }
}
