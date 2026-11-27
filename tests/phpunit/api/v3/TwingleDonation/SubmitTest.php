<?php
/*------------------------------------------------------------+
| SYSTOPIA Twingle Integration                                |
| Copyright (C) 2025 SYSTOPIA                                 |
| Author: J. Schuppe (schuppe@systopia.de)                    |
+-------------------------------------------------------------+
| This program is released as free software under the         |
| Affero GPL license. You can redistribute it and/or          |
| modify it under the terms of this license which you         |
| can read by viewing the included agpl.txt or online         |
| at www.gnu.org/licenses/agpl.html. Removal of this          |
| copyright header is strictly prohibited without             |
| written permission from the original author(s).             |
+-------------------------------------------------------------*/

declare(strict_types = 1);

use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\Group;
use Civi\Api4\GroupContact;
use Civi\Api4\Membership;
use Civi\Api4\MembershipType;
use Civi\Twingle\AbstractTwingleHeadlessTestCase;
use CRM_Twingle_ExtensionUtil as E;

/**
 * TwingleDonation.Submit API Test Case
 * This is a generic test class implemented with PHPUnit.
 *
 * @group headless
 * @covers ::civicrm_api3_twingle_donation_Submit
 */
class api_v3_TwingleDonation_SubmitTest extends AbstractTwingleHeadlessTestCase {

  use \Civi\Test\Api3TestTrait;

  private const PROJECT_ID = 'tw583f49b20c7bf';

  private const BOOKING_DATE = '20250424080844';

  private const CONFIRMATION_DATE = '20250424100831';

  private const SUBMISSION = [
    'project_id' => self::PROJECT_ID,
    'trx_id' => 'GL947LC',
    'parent_trx_id' => NULL,
    'confirmed_at' => self::CONFIRMATION_DATE,
    'booked_at' => self::BOOKING_DATE,
    'purpose' => 'Schulprojekte',
    'amount' => 1000,
    'currency' => 'EUR',
    'remarks' => NULL,
    'user_email' => 'test@example.org',
    'user_country' => 'DE',
    'user_language' => 'de',
    'payment_method' => 'creditcard',
    'donation_rhythm' => 'one_time',
    'is_anonymous' => 0,
    'newsletter' => 0,
    'postinfo' => 0,
    'donation_receipt' => 0,
    'user_title' => NULL,
    'user_firstname' => NULL,
    'user_lastname' => NULL,
    'user_gender' => NULL,
    'user_street' => NULL,
    'user_postal_code' => NULL,
    'user_city' => NULL,
    'user_telephone' => NULL,
    'user_company' => NULL,
    'user_extrafield' => NULL,
  ];

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void {
    \Civi::settings()->revert('twingle_prevent_same_name_organizations');
    parent::tearDown();
  }

  /**
   * Test contribution date selection.
   */
  public function testContributionDate(): void {
    /** @var array{values: array{contribution: array{id: int|string, receive_date: string}}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', self::SUBMISSION);
    // Assert that booking date has been used as contribution date when configured (profile default).
    // The returned format is different depending on the CiviCRM version.
    self::assertEquals(
      new \DateTime(self::BOOKING_DATE),
      new \DateTime($result['values']['contribution']['receive_date'])
    );

    // TODO: Test date selection with a submission without a booking date.

    // Set profile to not use booking date and submit a new transaction.
    $profile = \CRM_Twingle_Profile::getProfileForProject(self::PROJECT_ID);
    $profile->setAttribute('use_booking_date', FALSE);
    $profile->saveProfile();

    /** @var array{values: array{contribution: array{id: int|string, receive_date: string}}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', ['trx_id' => 'GL947LD'] + self::SUBMISSION);
    // Assert that confirmation date has been used as contribution date when configured.
    // The returned format is different depending on the CiviCRM version.
    self::assertEquals(
      new \DateTime(self::CONFIRMATION_DATE),
      new \DateTime($result['values']['contribution']['receive_date'])
    );
  }

  /**
   * Test that a submission with a company records the contribution on the
   * organisation and adds the organisation to the donation receipt groups.
   */
  public function testCompanySubmission(): void {
    $group_id = (int) Group::create(FALSE)
      ->addValue('title', 'Donation receipts')
      ->execute()
      ->single()['id'];
    $profile = \CRM_Twingle_Profile::getProfileForProject(self::PROJECT_ID);
    $profile->setAttribute('donation_receipt_groups', [$group_id]);
    $profile->saveProfile();

    /** @var array{values: array{contact: int, organization: int, contribution: array{id: int|string}}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', [
      'user_firstname' => 'Erika',
      'user_lastname' => 'Mustermann',
      'user_company' => 'Example GmbH',
      'donation_receipt' => 1,
    ] + self::SUBMISSION);

    $organisation_id = $result['values']['organization'];
    self::assertNotEquals($result['values']['contact'], $organisation_id);
    self::assertSame(
      $organisation_id,
      Contribution::get(FALSE)
        ->addSelect('contact_id')
        ->addWhere('id', '=', $result['values']['contribution']['id'])
        ->execute()
        ->single()['contact_id']
    );
    self::assertSame(
      [$organisation_id],
      GroupContact::get(FALSE)
        ->addSelect('contact_id')
        ->addWhere('group_id', '=', $group_id)
        ->addWhere('status', '=', 'Added')
        ->execute()
        ->column('contact_id')
    );
  }

  /**
   * Test that, with same-name organizations prevented, a company named like
   * the donor is a private donation: no organisation and no employer, the
   * contribution on the individual.
   *
   * @dataProvider donorNames
   */
  public function testCompanyNamedLikeTheDonor(string $company): void {
    \Civi::settings()->set('twingle_prevent_same_name_organizations', TRUE);
    $organisations = Contact::get(FALSE)->addWhere('contact_type', '=', 'Organization');
    $count = $organisations->execute()->count();

    /** @var array{values: array{contact: int, contribution: array{id: int|string}}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', [
      'user_firstname' => 'Erika',
      'user_lastname' => 'Mustermann',
      'user_company' => $company,
    ] + self::SUBMISSION);

    self::assertArrayNotHasKey('organization', $result['values']);
    self::assertCount($count, $organisations->execute());
    self::assertNull(
      Contact::get(FALSE)
        ->addSelect('employer_id')
        ->addWhere('id', '=', $result['values']['contact'])
        ->execute()
        ->single()['employer_id']
    );
    self::assertSame(
      $result['values']['contact'],
      Contribution::get(FALSE)
        ->addSelect('contact_id')
        ->addWhere('id', '=', $result['values']['contribution']['id'])
        ->execute()
        ->single()['contact_id']
    );
  }

  /**
   * @return array<string, array{string}>
   */
  public static function donorNames(): array {
    return [
      'first name first' => ['Erika Mustermann'],
      'last name first' => ['Mustermann Erika'],
      'last name, first name' => ['Mustermann, Erika'],
      'other case and spacing' => [' erika  MUSTERMANN '],
      'no space after the comma' => ['Mustermann,Erika'],
      'non-breaking spaces' => ["\u{00A0}Erika\u{00A0}Mustermann\u{00A0}"],
    ];
  }

  /**
   * Test that, by default, a company named like the donor is an organisation.
   */
  public function testCompanyNamedLikeTheDonorByDefault(): void {
    /** @var array{values: array{contact: int, organization: int, contribution: array{id: int|string}}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', [
      'user_firstname' => 'Erika',
      'user_lastname' => 'Mustermann',
      'user_company' => 'Erika Mustermann',
    ] + self::SUBMISSION);

    self::assertSame(
      'Erika Mustermann',
      Contact::get(FALSE)
        ->addSelect('organization_name')
        ->addWhere('id', '=', $result['values']['organization'])
        ->execute()
        ->single()['organization_name']
    );
    self::assertSame(
      $result['values']['organization'],
      Contribution::get(FALSE)
        ->addSelect('contact_id')
        ->addWhere('id', '=', $result['values']['contribution']['id'])
        ->execute()
        ->single()['contact_id']
    );
  }

  /**
   * Test that, with same-name organizations prevented, a company merely
   * containing the donor's name is an organisation.
   */
  public function testCompanyContainingTheDonorName(): void {
    \Civi::settings()->set('twingle_prevent_same_name_organizations', TRUE);
    /** @var array{values: array{organization: int, contribution: array{id: int|string}}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', [
      'user_firstname' => 'Erika',
      'user_lastname' => 'Mustermann',
      'user_company' => 'Mustermann GmbH',
    ] + self::SUBMISSION);

    self::assertSame(
      $result['values']['organization'],
      Contribution::get(FALSE)
        ->addSelect('contact_id')
        ->addWhere('id', '=', $result['values']['contribution']['id'])
        ->execute()
        ->single()['contact_id']
    );
  }

  /**
   * Test that an instalment is recorded on the contact of its recurring
   * contribution, whatever company the instalment names, and that this contact
   * joins the donation receipt groups.
   */
  public function testInstalmentOnTheContactOfTheRecurringContribution(): void {
    $group_id = (int) Group::create(FALSE)
      ->addValue('title', 'Donation receipts')
      ->execute()
      ->single()['id'];
    $profile = \CRM_Twingle_Profile::getProfileForProject(self::PROJECT_ID);
    $profile->setAttribute('donation_receipt_groups', [$group_id]);
    $profile->saveProfile();

    $recurring = [
      'donation_rhythm' => 'monthly',
      'user_firstname' => 'Erika',
      'user_lastname' => 'Mustermann',
    ] + self::SUBMISSION;
    /** @var array{values: array{contact: int, contribution: array{id: int|string}}} $first */
    $first = civicrm_api3('TwingleDonation', 'submit', $recurring);
    /** @var array{values: array{organization: int, contribution: array{id: int|string}}} $instalment */
    $instalment = civicrm_api3('TwingleDonation', 'submit', [
      'trx_id' => 'GL947LD',
      'parent_trx_id' => self::SUBMISSION['trx_id'],
      'user_company' => 'Example GmbH',
      'donation_receipt' => 1,
    ] + $recurring);

    $recur_id = Contribution::get(FALSE)
      ->addSelect('contribution_recur_id')
      ->addWhere('id', '=', $first['values']['contribution']['id'])
      ->execute()
      ->single()['contribution_recur_id'];
    $contribution = Contribution::get(FALSE)
      ->addSelect('contact_id', 'contribution_recur_id')
      ->addWhere('id', '=', $instalment['values']['contribution']['id'])
      ->execute()
      ->single();
    self::assertArrayHasKey('organization', $instalment['values']);
    self::assertNotNull($recur_id);
    self::assertSame($recur_id, $contribution['contribution_recur_id']);
    self::assertSame($first['values']['contact'], $contribution['contact_id']);
    self::assertSame(
      [$first['values']['contact']],
      GroupContact::get(FALSE)
        ->addSelect('contact_id')
        ->addWhere('group_id', '=', $group_id)
        ->addWhere('status', '=', 'Added')
        ->execute()
        ->column('contact_id')
    );
  }

  /**
   * Test that a company submission creates the membership for the individual
   * by default and for the organisation when the profile says so.
   */
  public function testCompanyMembership(): void {
    $membership_type_id = (int) MembershipType::create(FALSE)
      ->addValue('name', 'Supporter')
      ->addValue('member_of_contact_id', 1)
      ->addValue('financial_type_id', 1)
      ->addValue('duration_unit', 'year')
      ->addValue('duration_interval', 1)
      ->addValue('period_type', 'rolling')
      ->execute()
      ->single()['id'];
    $profile = \CRM_Twingle_Profile::getProfileForProject(self::PROJECT_ID);
    $profile->setAttribute('membership_type_id', $membership_type_id);
    $profile->saveProfile();
    $submission = [
      'user_firstname' => 'Erika',
      'user_lastname' => 'Mustermann',
      'user_company' => 'Example GmbH',
    ] + self::SUBMISSION;

    /** @var array{values: array{contact: int, organization: int, membership: array{id: int|string}}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', $submission);
    self::assertSame($result['values']['contact'], self::getMembershipContactId($result['values']['membership']['id']));

    $profile->setAttribute('membership_for_organisation', TRUE);
    $profile->saveProfile();
    /** @var array{values: array{contact: int, organization: int, membership: array{id: int|string}}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', ['trx_id' => 'GL947LD'] + $submission);
    self::assertSame(
      $result['values']['organization'],
      self::getMembershipContactId($result['values']['membership']['id'])
    );
  }

  private static function getMembershipContactId(int|string $membership_id): int {
    return Membership::get(FALSE)
      ->addSelect('contact_id')
      ->addWhere('id', '=', $membership_id)
      ->execute()
      ->single()['contact_id'];
  }

  /**
   * Test that a submission without a company records the contribution on the
   * individual.
   */
  public function testIndividualSubmission(): void {
    /** @var array{values: array{contact: int, contribution: array{id: int|string}}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', self::SUBMISSION);

    self::assertArrayNotHasKey('organization', $result['values']);
    self::assertSame(
      $result['values']['contact'],
      Contribution::get(FALSE)
        ->addSelect('contact_id')
        ->addWhere('id', '=', $result['values']['contribution']['id'])
        ->execute()
        ->single()['contact_id']
    );
  }

}
