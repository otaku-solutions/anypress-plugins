<?php

namespace Tests\Unit\Moving;

use AnyPressClient\Moving\ARMemberAddresses;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\TestCase;

class ARMemberAddressesTest extends TestCase
{
    public static function labels(): array
    {
        return [
            'mailing address' => ['Mailing Address', 'text_3n8k2', 'address_1'],
            'street' => ['Street', 'street', 'address_1'],
            'second line' => ['Address Line 2', 'text_a', 'address_2'],
            'apartment' => ['Apt / Suite', 'text_b', 'address_2'],
            'city, state, zip' => ['City, State, Zip', 'text_9q1zt', 'city_state_zip'],
            'city and postcode' => ['Town / Postcode', 'text_c', 'city_state_zip'],
            'city' => ['City', 'city', 'city'],
            'state' => ['State/Province', 'text_d', 'state'],
            'zip' => ['Zip Code', 'zip', 'postcode'],
            'country, built in' => ['Country/Region', 'country', 'country'],
            'email address is not one' => ['Email Address', 'user_email', ''],
            'website is not one' => ['Website Address', 'user_url', ''],
            'other fields' => ['Gender', 'gender', ''],
        ];
    }

    #[DataProvider('labels')]
    public function test_a_profile_field_is_matched_to_an_address_part_by_its_label(string $label, string $key, string $part): void
    {
        $this->assertSame($part, ARMemberAddresses::part($label, $key));
    }

    public static function lines(): array
    {
        return [
            'state code' => ['Portland, OR 97201', ['city' => 'Portland', 'state' => 'OR', 'postcode' => '97201']],
            'state name, ZIP+4' => ['Salem, Oregon 97301-1234', ['city' => 'Salem', 'state' => 'Oregon', 'postcode' => '97301-1234']],
            'no comma' => ['Portland OR 97201', ['city' => 'Portland', 'state' => 'OR', 'postcode' => '97201']],
            'commas all through' => ['Portland, OR, 97201', ['city' => 'Portland', 'state' => 'OR', 'postcode' => '97201']],
            'Canadian postcode' => ['Toronto, ON M5V 2T6', ['city' => 'Toronto', 'state' => 'ON', 'postcode' => 'M5V 2T6']],
            'no postcode' => ['Portland, Oregon', ['city' => 'Portland', 'state' => 'Oregon', 'postcode' => '']],
            'just a city' => ['Portland', ['city' => 'Portland', 'state' => '', 'postcode' => '']],
        ];
    }

    #[DataProvider('lines')]
    public function test_a_city_state_zip_line_is_split(string $line, array $parts): void
    {
        $this->assertSame($parts, ARMemberAddresses::split($line));
    }
}
