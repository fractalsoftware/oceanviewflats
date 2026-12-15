<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Domain\Fulfillment;

use InvalidArgumentException;
use OceanViewFlats\Domain\Fulfillment\GuestRegistrySubmission;
use OceanViewFlats\Domain\Fulfillment\OccupantDetails;
use PHPUnit\Framework\TestCase;

final class GuestRegistrySubmissionTest extends TestCase
{
    public function testInstantiationAndGetters(): void
    {
        $occupant1 = new OccupantDetails(1, 'Alice Smith', 30, 'Passport', 'P10001');
        $occupant2 = new OccupantDetails(2, 'Bob Smith', 32, 'Passport', 'P10002');

        $submission = new GuestRegistrySubmission(
            reservationCode: 'ovf_res_123',
            propertyId: '1606',
            checkIn: '2026-10-01',
            checkOut: '2026-10-05',
            occupants: [$occupant1, $occupant2],
            primaryGuestEmail: 'alice@example.com',
            carPlates: 'XYZ-123',
            carModel: 'Toyota RAV4',
            ipAddress: '190.25.10.5',
            lang: 'en'
        );

        $this->assertSame('ovf_res_123', $submission->reservationCode);
        $this->assertSame('1606', $submission->propertyId);
        $this->assertSame('2026-10-01', $submission->checkIn);
        $this->assertSame('2026-10-05', $submission->checkOut);
        $this->assertSame(2, $submission->getGuestCount());
        $this->assertSame('alice@example.com', $submission->primaryGuestEmail);
        $this->assertSame('alice@example.com', $submission->getPrimaryOccupant()?->email);
        $this->assertSame('XYZ-123', $submission->carPlates);
        $this->assertSame('Toyota RAV4', $submission->carModel);
        $this->assertSame('190.25.10.5', $submission->ipAddress);
        $this->assertSame('en', $submission->lang);
    }

    public function testGetPrimaryOccupantReturnsNullWhenEmpty(): void
    {
        $submission = new GuestRegistrySubmission(
            reservationCode: 'ovf_res_empty',
            propertyId: '1606',
            checkIn: '2026-10-01',
            checkOut: '2026-10-05',
            occupants: [],
            primaryGuestEmail: 'primary@example.com'
        );

        $this->assertSame(0, $submission->getGuestCount());
        $this->assertNull($submission->getPrimaryOccupant());
    }

    public function testThrowsWhenOccupantNotInstanceOfOccupantDetails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('All occupants must be instances of OccupantDetails.');

        new GuestRegistrySubmission(
            reservationCode: 'ovf_res_err',
            propertyId: '1606',
            checkIn: '2026-10-01',
            checkOut: '2026-10-05',
            occupants: ['not-an-occupant'],
            primaryGuestEmail: 'primary@example.com'
        );
    }

    public function testToArraySerializesSubmission(): void
    {
        $occupant = new OccupantDetails(1, 'Alice Smith', 30, 'Passport', 'P10001');
        $submission = new GuestRegistrySubmission(
            reservationCode: 'res_abc',
            propertyId: '1606',
            checkIn: '2026-10-01',
            checkOut: '2026-10-05',
            occupants: [$occupant],
            primaryGuestEmail: 'alice@example.com',
            carPlates: 'ABC-789',
            carModel: 'Mazda CX-5',
            ipAddress: '127.0.0.1',
            lang: 'es'
        );

        $array = $submission->toArray();

        $this->assertSame('res_abc', $array['reservation_code']);
        $this->assertSame('1606', $array['property_id']);
        $this->assertSame('2026-10-01', $array['check_in']);
        $this->assertSame('2026-10-05', $array['check_out']);
        $this->assertSame('alice@example.com', $array['primary_guest_email']);
        $this->assertSame('alice@example.com', $array['guest_email_1']);
        $this->assertSame('ABC-789', $array['car_plates']);
        $this->assertSame('Mazda CX-5', $array['car_model']);
        $this->assertSame('127.0.0.1', $array['ip_address']);
        $this->assertSame('es', $array['lang']);
        $this->assertCount(1, $array['occupants']);
        $this->assertSame('Alice Smith', $array['occupants'][0]['name']);
        $this->assertSame('alice@example.com', $array['occupants'][0]['email']);
    }

    public function testFromArrayWithStructuredOccupants(): void
    {
        $data = [
            'reservation_code' => 'res_struct_1',
            'property_id' => '1707',
            'check_in' => '2026-11-10',
            'check_out' => '2026-11-15',
            'primary_guest_email' => 'maria.lopez@example.com',
            'occupants' => [
                [
                    'index' => 1,
                    'name' => 'Maria Lopez',
                    'age' => 29,
                    'doc_type' => 'National ID',
                    'doc_num' => '987654321',
                ],
            ],
            'car_plates' => 'COL-999',
            'car_model' => 'Renault Duster',
            'ip_address' => '181.50.20.1',
            'lang' => 'es',
        ];

        $submission = GuestRegistrySubmission::fromArray($data);

        $this->assertSame('res_struct_1', $submission->reservationCode);
        $this->assertSame('1707', $submission->propertyId);
        $this->assertSame(1, $submission->getGuestCount());
        $this->assertSame('maria.lopez@example.com', $submission->primaryGuestEmail);
        $primary = $submission->getPrimaryOccupant();
        $this->assertNotNull($primary);
        $this->assertSame('Maria Lopez', $primary->name);
        $this->assertSame('maria.lopez@example.com', $primary->email);
        $this->assertSame('COL-999', $submission->carPlates);
        $this->assertSame('Renault Duster', $submission->carModel);
    }

    public function testFromArrayWithFlatFormData(): void
    {
        $postData = [
            'code' => 'res_flat_99',
            'property' => '1707',
            'check_in' => '2026-12-01',
            'check_out' => '2026-12-06',
            'guest_email_1' => 'carlos.gomez@example.com',
            'guest_count' => '2',
            'guest_name_1' => 'Carlos Gomez',
            'guest_age_1' => '35',
            'guest_doc_type_1' => 'Cédula de Ciudadanía',
            'guest_doc_num_1' => '79001122',
            'guest_name_2' => 'Ana Gomez',
            'guest_age_2' => '33',
            'guest_doc_type_2' => 'Cédula de Ciudadanía',
            'guest_doc_num_2' => '52003344',
            'car_plates' => '',
            'car_model' => '',
            'REMOTE_ADDR' => '192.168.1.50',
            'lang' => '',
        ];

        $submission = GuestRegistrySubmission::fromArray($postData);

        $this->assertSame('res_flat_99', $submission->reservationCode);
        $this->assertSame('1707', $submission->propertyId);
        $this->assertSame('2026-12-01', $submission->checkIn);
        $this->assertSame('2026-12-06', $submission->checkOut);
        $this->assertSame(2, $submission->getGuestCount());
        $this->assertSame('carlos.gomez@example.com', $submission->primaryGuestEmail);
        $this->assertNull($submission->carPlates);
        $this->assertNull($submission->carModel);
        $this->assertSame('192.168.1.50', $submission->ipAddress);
        $this->assertSame('es', $submission->lang);

        $primary = $submission->getPrimaryOccupant();
        $this->assertNotNull($primary);
        $this->assertSame('Carlos Gomez', $primary->name);
        $this->assertSame('79001122', $primary->docNum);
        $this->assertSame('carlos.gomez@example.com', $primary->email);

        $second = $submission->occupants[1];
        $this->assertSame('Ana Gomez', $second->name);
        $this->assertSame('52003344', $second->docNum);
        $this->assertNull($second->email);
    }

    public function testThrowsWhenPrimaryGuestEmailIsMissingOrInvalid(): void
    {
        $occupant = new OccupantDetails(1, 'Jane Doe', 30, 'Passport', 'P12345');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Primary guest email must be a valid email address up to 100 characters.');

        new GuestRegistrySubmission(
            reservationCode: 'res_invalid_email',
            propertyId: '1606',
            checkIn: '2026-10-01',
            checkOut: '2026-10-05',
            occupants: [$occupant],
            primaryGuestEmail: 'not-an-email'
        );
    }

    public function testThrowsWhenPrimaryGuestEmailTooLong(): void
    {
        $occupant = new OccupantDetails(1, 'Jane Doe', 30, 'Passport', 'P12345');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Primary guest email must be a valid email address up to 100 characters.');

        new GuestRegistrySubmission(
            reservationCode: 'res_long_email',
            propertyId: '1606',
            checkIn: '2026-10-01',
            checkOut: '2026-10-05',
            occupants: [$occupant],
            primaryGuestEmail: str_repeat('a', 95) . '@test.com'
        );
    }

    public function testThrowsWhenPrimaryOccupantEmailMismatchesPrimaryGuestEmail(): void
    {
        $occupant = new OccupantDetails(1, 'Jane Doe', 30, 'Passport', 'P12345', 'one@example.com');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Primary occupant email must match primary guest email.');

        new GuestRegistrySubmission(
            reservationCode: 'res_mismatch',
            propertyId: '1606',
            checkIn: '2026-10-01',
            checkOut: '2026-10-05',
            occupants: [$occupant],
            primaryGuestEmail: 'two@example.com'
        );
    }

    public function testFromArrayExtractsEmailFromVariousKeys(): void
    {
        // 1. primary_email
        $sub1 = GuestRegistrySubmission::fromArray([
            'reservation_code' => 'res_1',
            'property_id' => '1606',
            'check_in' => '2026-10-01',
            'check_out' => '2026-10-05',
            'primary_email' => 'primary@example.com',
            'occupants' => [['name' => 'Guest 1', 'age' => 20, 'doc_type' => 'Passport', 'doc_num' => 'P1']],
        ]);
        $this->assertSame('primary@example.com', $sub1->primaryGuestEmail);

        // 2. guest_email
        $sub2 = GuestRegistrySubmission::fromArray([
            'reservation_code' => 'res_2',
            'property_id' => '1606',
            'check_in' => '2026-10-01',
            'check_out' => '2026-10-05',
            'guest_email' => 'guest@example.com',
            'occupants' => [['name' => 'Guest 1', 'age' => 20, 'doc_type' => 'Passport', 'doc_num' => 'P1']],
        ]);
        $this->assertSame('guest@example.com', $sub2->primaryGuestEmail);

        // 3. fallback to occupants[0]['email']
        $sub3 = GuestRegistrySubmission::fromArray([
            'reservation_code' => 'res_3',
            'property_id' => '1606',
            'check_in' => '2026-10-01',
            'check_out' => '2026-10-05',
            'occupants' => [['name' => 'Guest 1', 'age' => 20, 'doc_type' => 'Passport', 'doc_num' => 'P1', 'email' => 'occupant@example.com']],
        ]);
        $this->assertSame('occupant@example.com', $sub3->primaryGuestEmail);
    }

    public function testCompanionGuestsEmailIsAlwaysNull(): void
    {
        // 1. In flat form data with companion emails
        $subForm = GuestRegistrySubmission::fromArray([
            'reservation_code' => 'res_companions_form',
            'property_id' => '1606',
            'check_in' => '2026-10-01',
            'check_out' => '2026-10-05',
            'primary_email' => 'primary@example.com',
            'guest_count' => 3,
            'guest_name_1' => 'Primary Guest',
            'guest_age_1' => 30,
            'guest_doc_type_1' => 'Passport',
            'guest_doc_num_1' => 'P111',
            'guest_name_2' => 'Companion Two',
            'guest_age_2' => 28,
            'guest_doc_type_2' => 'Passport',
            'guest_doc_num_2' => 'P222',
            'guest_email_2' => 'companion2@example.com',
            'guest_name_3' => 'Companion Three',
            'guest_age_3' => 26,
            'guest_doc_type_3' => 'Passport',
            'guest_doc_num_3' => 'P333',
            'guest_email_3' => 'companion3@example.com',
        ]);

        $this->assertSame('primary@example.com', $subForm->occupants[0]->email);
        $this->assertNull($subForm->occupants[1]->email);
        $this->assertNull($subForm->occupants[2]->email);

        // 2. In array form data where companion has email
        $subArray = GuestRegistrySubmission::fromArray([
            'reservation_code' => 'res_companions_arr',
            'property_id' => '1606',
            'check_in' => '2026-10-01',
            'check_out' => '2026-10-05',
            'primary_email' => 'primary@example.com',
            'occupants' => [
                ['name' => 'Primary', 'age' => 30, 'doc_type' => 'Passport', 'doc_num' => 'P1', 'email' => 'primary@example.com'],
                ['name' => 'Companion', 'age' => 25, 'doc_type' => 'Passport', 'doc_num' => 'P2', 'email' => 'companion@example.com'],
            ],
        ]);

        $this->assertSame('primary@example.com', $subArray->occupants[0]->email);
        $this->assertNull($subArray->occupants[1]->email);

        // 3. Directly passed OccupantDetails objects
        $occ1 = new OccupantDetails(1, 'Primary', 30, 'Passport', 'P1', 'primary@example.com');
        $occ2 = new OccupantDetails(2, 'Companion', 25, 'Passport', 'P2', 'companion@example.com');
        $subDirect = new GuestRegistrySubmission(
            reservationCode: 'res_companions_direct',
            propertyId: '1606',
            checkIn: '2026-10-01',
            checkOut: '2026-10-05',
            occupants: [$occ1, $occ2],
            primaryGuestEmail: 'primary@example.com'
        );

        $this->assertSame('primary@example.com', $subDirect->occupants[0]->email);
        $this->assertNull($subDirect->occupants[1]->email);
    }

    public function testReconstructionPreservesStructuredOccupantFields(): void
    {
        $occ1 = new OccupantDetails(
            index: 1,
            firstName: 'Ana',
            lastName: 'Gomez',
            middleName: 'Maria',
            secondLastName: 'Lopez',
            age: 29,
            docType: 'Passport',
            docNum: 'PA987654',
            phone: '+57 311 000 1122',
            country: 'COLOMBIA'
        );
        $occ2 = new OccupantDetails(
            index: 2,
            firstName: 'Pedro',
            lastName: 'Gomez',
            age: 31,
            docType: 'Passport',
            docNum: 'PA987655',
            email: 'pedro@example.com',
            phone: '+57 311 000 3344',
            country: 'COLOMBIA'
        );

        $submission = new GuestRegistrySubmission(
            reservationCode: 'res_struct_test',
            propertyId: '1606',
            checkIn: '2026-10-01',
            checkOut: '2026-10-05',
            occupants: [$occ1, $occ2],
            primaryGuestEmail: 'ana.gomez@example.com'
        );

        $p1 = $submission->occupants[0];
        $this->assertSame('ana.gomez@example.com', $p1->email);
        $this->assertSame('Ana', $p1->firstName);
        $this->assertSame('Gomez', $p1->lastName);
        $this->assertSame('Maria', $p1->middleName);
        $this->assertSame('Lopez', $p1->secondLastName);
        $this->assertSame('+57 311 000 1122', $p1->phone);
        $this->assertSame('COLOMBIA', $p1->country);

        $p2 = $submission->occupants[1];
        $this->assertNull($p2->email);
        $this->assertSame('Pedro', $p2->firstName);
        $this->assertSame('Gomez', $p2->lastName);
        $this->assertSame('+57 311 000 3344', $p2->phone);
        $this->assertSame('COLOMBIA', $p2->country);
    }

    public function testFromArrayExtractsStructuredOccupantFields(): void
    {
        $submission = GuestRegistrySubmission::fromArray([
            'reservation_code' => 'res_struct_form',
            'property_id' => '1606',
            'check_in' => '2026-10-01',
            'check_out' => '2026-10-05',
            'guest_email_1' => 'ana@example.com',
            'guest_first_name_1' => 'Ana',
            'guest_last_name_1' => 'Silva',
            'guest_phone_1' => '+57 300 123 4567',
            'guest_country_1' => 'COLOMBIA',
            'guest_age_1' => 30,
            'guest_doc_type_1' => 'Passport',
            'guest_doc_num_1' => 'PA123456',
            'guest_first_name_2' => 'Mateo',
            'guest_last_name_2' => 'Silva',
            'guest_phone_2' => '+57 300 765 4321',
            'guest_country_2' => 'COLOMBIA',
            'guest_age_2' => 8,
            'guest_doc_type_2' => 'Tarjeta de Identidad',
            'guest_doc_num_2' => 'TI998877',
            'guest_count' => 2,
        ]);

        $this->assertSame(2, $submission->getGuestCount());

        $g1 = $submission->occupants[0];
        $this->assertSame('Ana Silva', $g1->name);
        $this->assertSame('Ana', $g1->firstName);
        $this->assertSame('Silva', $g1->lastName);
        $this->assertSame('+57 300 123 4567', $g1->phone);
        $this->assertSame('COLOMBIA', $g1->country);
        $this->assertSame('PA', $g1->getPortalDocType());

        $g2 = $submission->occupants[1];
        $this->assertSame('Mateo Silva', $g2->name);
        $this->assertSame('Mateo', $g2->firstName);
        $this->assertSame('Silva', $g2->lastName);
        $this->assertSame('+57 300 765 4321', $g2->phone);
        $this->assertSame('COLOMBIA', $g2->country);
        $this->assertSame('TI', $g2->getPortalDocType());
    }

    public function testFromArrayFallsBackToRootPhoneAndCountry(): void
    {
        $submission = GuestRegistrySubmission::fromArray([
            'reservation_code' => 'res_fallback',
            'property_id' => '1606',
            'check_in' => '2026-10-01',
            'check_out' => '2026-10-05',
            'primary_guest_email' => 'root@example.com',
            'phone' => '+1 415 555 2671',
            'country' => 'ESTADOS UNIDOS',
            'guest_first_name_1' => 'John',
            'guest_last_name_1' => 'Smith',
            'guest_age_1' => 40,
            'guest_doc_type_1' => 'Passport',
            'guest_doc_num_1' => 'US123456',
            'guest_count' => 1,
        ]);

        $g1 = $submission->occupants[0];
        $this->assertSame('+1 415 555 2671', $g1->phone);
        $this->assertSame('ESTADOS UNIDOS', $g1->country);
    }

    public function testOccupantIsMinorAndSubmissionHasMinorOccupant(): void
    {
        $adult = new OccupantDetails(1, 'Adult Guest', 25, 'Passport', 'PA123456');
        $minorByAge = new OccupantDetails(2, 'Child Guest', 12, 'Passport', 'PA654321');
        $minorByTi = new OccupantDetails(3, 'Teen Guest', 18, 'Tarjeta de Identidad', 'TI112233');
        $minorByRc = new OccupantDetails(4, 'Infant Guest', 19, 'Registro Civil', 'RC445566');

        $this->assertFalse($adult->isMinor());
        $this->assertTrue($minorByAge->isMinor());
        $this->assertTrue($minorByTi->isMinor());
        $this->assertTrue($minorByRc->isMinor());

        $adultOnlySub = GuestRegistrySubmission::fromArray([
            'reservation_code' => 'res_adult',
            'property_id' => '1606',
            'check_in' => '2026-10-01',
            'check_out' => '2026-10-05',
            'primary_guest_email' => 'adult@example.com',
            'occupants' => [$adult],
        ]);
        $this->assertFalse($adultOnlySub->hasMinorOccupant());
        $this->assertFalse($adultOnlySub->privacyConsent);
        $this->assertFalse($adultOnlySub->minorGuardianConsent);
        $this->assertSame('2026-10', $adultOnlySub->privacyPolicyVersion);

        $minorSub = GuestRegistrySubmission::fromArray([
            'reservation_code' => 'res_minor',
            'property_id' => '1606',
            'check_in' => '2026-10-01',
            'check_out' => '2026-10-05',
            'primary_guest_email' => 'adult@example.com',
            'occupants' => [$adult, $minorByAge],
            'privacy_consent' => '1',
            'minor_guardian_consent' => '1',
            'privacy_policy_version' => '2026-10',
        ]);
        $this->assertTrue($minorSub->hasMinorOccupant());
        $this->assertTrue($minorSub->privacyConsent);
        $this->assertTrue($minorSub->minorGuardianConsent);
        $this->assertSame('2026-10', $minorSub->privacyPolicyVersion);
    }

    public function testOccupantDetailsCountsMultibyteUtf8CharactersForLengthBounds(): void
    {
        // 80 accented characters = 160 UTF-8 bytes, but <= 100 characters (must succeed)
        $accentedName = str_repeat('é', 80);
        $accentedOccupant = new OccupantDetails(1, $accentedName, 30, 'Passport', 'PA123456');
        $this->assertSame($accentedName, $accentedOccupant->name);

        // 40 Japanese characters = 120 UTF-8 bytes, but <= 100 characters (must succeed)
        $japaneseName = str_repeat('山', 40);
        $japaneseOccupant = new OccupantDetails(1, $japaneseName, 30, 'Passport', str_repeat('番', 30));
        $this->assertSame($japaneseName, $japaneseOccupant->name);

        // 1 Japanese character = 3 UTF-8 bytes, but < 2 characters (must fail)
        try {
            new OccupantDetails(1, '山', 30, 'Passport', 'PA123456');
            $this->fail('Expected single-character multibyte name to be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('between 2 and 100 characters', $e->getMessage());
        }

        // 1 Japanese character document number = 3 UTF-8 bytes, but < 2 characters (must fail)
        try {
            new OccupantDetails(1, '山田 太郎', 30, 'Passport', '番');
            $this->fail('Expected single-character multibyte document number to be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('between 2 and 50 characters', $e->getMessage());
        }

        // 25 multibyte phone chars = > 30 UTF-8 bytes, but <= 30 characters (must succeed)
        $multibytePhone = str_repeat('３', 25);
        $phoneOcc = new OccupantDetails(1, '山田 太郎', 30, 'Passport', 'PA123456', null, null, null, $multibytePhone);
        $this->assertSame($multibytePhone, $phoneOcc->phone);

        // 5 multibyte phone chars = 15 UTF-8 bytes, but < 6 characters (must fail)
        try {
            new OccupantDetails(1, '山田 太郎', 30, 'Passport', 'PA123456', null, null, null, str_repeat('３', 5));
            $this->fail('Expected 5-character multibyte phone to be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('between 6 and 30 characters', $e->getMessage());
        }

        // Raw apostrophe/ampersand names remain uncorrupted in DTO and escape cleanly at HTML render boundary
        $specialOcc = new OccupantDetails(1, "José O'Connor & Sons", 34, 'Passport', 'PA998877', "d'angelo@example.com");
        $this->assertSame("José O'Connor & Sons", $specialOcc->name);
        $specialSub = new GuestRegistrySubmission(
            reservationCode: 'res_escape_1',
            propertyId: '1707',
            checkIn: '2026-10-01',
            checkOut: '2026-10-05',
            occupants: [$specialOcc],
            primaryGuestEmail: "d'angelo@example.com"
        );
        $renderer = new \OceanViewFlats\Domain\Fulfillment\HostRegistryEmailRenderer();
        $renderedHtml = $renderer->renderHtml($specialSub, '0123456#');
        $this->assertStringContainsString('José O&#039;Connor &amp; Sons', $renderedHtml);
        $this->assertStringNotContainsString('&amp;#039;', $renderedHtml);
    }
}
