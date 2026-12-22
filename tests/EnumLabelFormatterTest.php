<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests;

use PhrameCms\Form\EnumLabelFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnumLabelFormatterTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function uppercaseAcronymProvider(): iterable
    {
        yield 'iucn_least_concern' => ['LC', 'LC'];
        yield 'iucn_near_threatened' => ['NT', 'NT'];
        yield 'iucn_vulnerable' => ['VU', 'VU'];
        yield 'iucn_endangered' => ['EN', 'EN'];
        yield 'iucn_critically_endangered' => ['CR', 'CR'];
        yield 'currency_usd' => ['USD', 'USD'];
        yield 'currency_eur' => ['EUR', 'EUR'];
        yield 'iso_code' => ['ISO', 'ISO'];
        yield 'alphanumeric_acronym' => ['HTTP2', 'HTTP2'];
        yield 'digit_between_uppercase' => ['B2B', 'B2B'];
        yield 'multibyte_uppercase_acronym' => ['ÖBB', 'ÖBB'];
        yield 'trimmed_uppercase_acronym' => ['  USD  ', 'USD'];
        yield 'separator_padded_single_acronym' => ['_USD_', 'USD'];
    }

    #[DataProvider('uppercaseAcronymProvider')]
    public function testPreservesStandaloneUppercaseAcronyms(string $input, string $expected): void
    {
        self::assertSame($expected, EnumLabelFormatter::humanize($input));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function mixedAcronymTokenProvider(): iterable
    {
        yield 'locale_code_snake' => ['en_US', 'En US'];
        yield 'leading_acronym_snake' => ['USD_price', 'USD Price'];
        yield 'trailing_acronym_snake' => ['price_USD', 'Price USD'];
        yield 'trailing_acronym_kebab' => ['status-CR', 'Status CR'];
        yield 'iucn_status_snake' => ['iucn_LC', 'Iucn LC'];
        yield 'alphanumeric_acronym_snake' => ['HTTP2_request', 'HTTP2 Request'];
        yield 'multibyte_acronym_snake' => ['ÖBB_ticket', 'ÖBB Ticket'];
        yield 'camel_case_trailing_acronym' => ['apiURL', 'Api URL'];
        yield 'camel_case_version_token' => ['apiV2', 'Api V2'];
        yield 'pascal_case_leading_acronym' => ['USDAmount', 'USD Amount'];
        yield 'camel_case_middle_acronym' => ['getHTTPResponse', 'Get HTTP Response'];
        yield 'alphanumeric_camel_case_acronym' => ['UTF8String', 'UTF8 String'];
        yield 'lowercase_digit_token_not_preserved' => ['http2_request', 'Http2 Request'];
        yield 'punctuation_suffix_not_treated_as_acronym' => ['USD!', 'Usd!'];
    }

    #[DataProvider('mixedAcronymTokenProvider')]
    public function testPreservesUppercaseAcronymsInMixedTokens(string $input, string $expected): void
    {
        self::assertSame($expected, EnumLabelFormatter::humanize($input));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function standardHumanizationProvider(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'whitespace_only' => ['   ', ''];
        yield 'separators_only' => ['___', '___'];
        yield 'snake_case_in_review' => ['in_review', 'In Review'];
        yield 'snake_case_broadleaf_deciduous' => ['broadleaf_deciduous', 'Broadleaf Deciduous'];
        yield 'kebab_case' => ['high-priority', 'High Priority'];
        yield 'camel_case' => ['firstName', 'First Name'];
        yield 'single_lowercase' => ['draft', 'Draft'];
        yield 'multibyte_snake_case' => ['über_groß', 'Über Groß'];
        yield 'screaming_snake_case' => ['HIGH_PRIORITY', 'High Priority'];
        yield 'screaming_kebab_case' => ['HIGH-PRIORITY', 'High Priority'];
        yield 'multibyte_screaming_snake_case' => ['ÜBER_GROSS', 'Über Gross'];
        yield 'already_humanized_label' => ['Dog Breeds', 'Dog Breeds'];
        yield 'already_humanized_mixed_brand' => ['iOS App', 'iOS App'];
        yield 'already_humanized_multibyte' => ['Über Uns', 'Über Uns'];
        yield 'lowercase_space_separated' => ['dog breeds', 'Dog Breeds'];
        yield 'trimmed_separator_padded_word' => ['  _hello_  ', 'Hello'];
    }

    #[DataProvider('standardHumanizationProvider')]
    public function testRetainsStandardEnumHumanization(string $input, string $expected): void
    {
        self::assertSame($expected, EnumLabelFormatter::humanize($input));
    }
}
