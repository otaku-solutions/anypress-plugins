<?php

namespace Tests\Unit;

use HeadlessFluentCart\Cart\CustomerFields;
use PHPUnit\Framework\TestCase;

final class CustomerFieldsTest extends TestCase
{
    public function testKeepsKnownFieldsAndCleansThem(): void
    {
        $clean = CustomerFields::clean([
            'billing_email'     => ' Shopper@Example.com ',
            'billing_country'   => 'us',
            'billing_city'      => '<b>Portland</b>',
            'ship_to_different' => 'true',
            'order_notes'       => "Leave at the door\nThanks",
        ]);

        $this->assertSame('Shopper@Example.com', $clean['billing_email']);
        $this->assertSame('US', $clean['billing_country']);
        $this->assertSame('Portland', $clean['billing_city']);
        $this->assertSame('yes', $clean['ship_to_different']);
        $this->assertSame("Leave at the door\nThanks", $clean['order_notes']);
    }

    public function testDropsUnknownSavedAddressAndNonScalarFields(): void
    {
        $clean = CustomerFields::clean([
            'billing_address_id' => '12',
            'shipping_method_id' => '3',
            'is_admin'           => 'yes',
            'billing_city'       => ['Portland'],
        ]);

        $this->assertSame([], $clean);
    }
}
