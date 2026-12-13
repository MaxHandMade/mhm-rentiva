<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Handover\HandoverRenderer;
use MHMRentiva\Admin\Booking\Legal\BusinessIdentity;
use MHMRentiva\Admin\Booking\Legal\LegalDocRenderer;
use WP_UnitTestCase;

/**
 * When an add-on says a document carries the site's details for a vehicle
 * someone else owns, both the agreement and the handover record name the
 * site's block "Intermediary platform" and print the owner's details the
 * add-on put in the payload before it was sealed.
 */
final class VendorOwnerLineTest extends WP_UnitTestCase
{
    private const NOTE = "Deniz Oto Kiralama\nTax office Kadıköy, tax number 1234567890";

    private static function business( string $source, string $note ): array
    {
        return array(
            'legal_name'       => 'Site Rent Ltd.',
            'address'          => 'Main St 1',
            'tax_id'           => '9999999999',
            'registry_id'      => '',
            'phone'            => '',
            'email'            => '',
            'incident_contact' => '',
            'extra'            => '' === $note ? array() : array( BusinessIdentity::VENDOR_NOTE => $note ),
            'source'           => $source,
            'warnings'         => array(),
        );
    }

    private static function doc( string $type, array $business ): array
    {
        return array(
            'doc_type'   => $type,
            'version'    => 1,
            'created_at' => 1765600000,
            'hash'       => str_repeat('a', 64),
            'hash_alg'   => 'sha256',
            'payload'    => array( 'business' => $business ),
        );
    }

    /**
     * @return array<string, array{0: callable}>
     */
    public static function renderers(): array
    {
        return array(
            'agreement' => array( static fn (array $b): string => LegalDocRenderer::html(self::doc('rental_agreement', $b), 'print') ),
            'handover'  => array( static fn (array $b): string => HandoverRenderer::html(self::doc(HandoverRecord::PICKUP, $b), true) ),
        );
    }

    /**
     * @dataProvider renderers
     */
    public function test_vendor_vehicle_names_the_platform_and_prints_the_owner( callable $render ): void
    {
        $html = $render(self::business('site_fallback_for_vendor', self::NOTE));

        $this->assertStringContainsString('<th scope="row">Intermediary platform</th>', $html);
        $this->assertStringNotContainsString('<th scope="row">Business</th>', $html);
        $this->assertStringContainsString('<th scope="row">Vehicle owner</th>', $html);
        // The agreement passes through wp_kses_post(), which writes <br>.
        $this->assertMatchesRegularExpression('~Deniz Oto Kiralama<br ?/?>\nTax office Kadıköy, tax number 1234567890~u', $html);
    }

    /**
     * @dataProvider renderers
     */
    public function test_site_vehicle_is_unchanged( callable $render ): void
    {
        $html = $render(self::business('site', ''));

        $this->assertStringContainsString('<th scope="row">Business</th>', $html);
        $this->assertStringNotContainsString('Intermediary platform', $html);
        $this->assertStringNotContainsString('Vehicle owner', $html);
    }

    /**
     * @dataProvider renderers
     */
    public function test_owner_note_is_escaped_and_ignored_when_not_text( callable $render ): void
    {
        $html = $render(self::business('site_fallback_for_vendor', '<script>alert(1)</script>'));
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);

        $business          = self::business('site_fallback_for_vendor', '');
        $business['extra'] = array( BusinessIdentity::VENDOR_NOTE => array( 'not', 'text' ) );
        $this->assertStringNotContainsString('Vehicle owner', $render($business));
    }

    public function test_the_filter_keeps_the_owner_note_through_normalisation(): void
    {
        $booking = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
        add_filter(
            'mhmrentiva_business_identity',
            static function ( array $id ): array {
                $id['source']                                 = 'site_fallback_for_vendor';
                $id['extra'][ BusinessIdentity::VENDOR_NOTE ] = self::NOTE;
                return $id;
            }
        );

        $identity = BusinessIdentity::for_booking($booking);
        remove_all_filters('mhmrentiva_business_identity');

        $this->assertSame(self::NOTE, BusinessIdentity::owner_note($identity));
        $this->assertSame('Intermediary platform', BusinessIdentity::heading($identity));
    }
}
