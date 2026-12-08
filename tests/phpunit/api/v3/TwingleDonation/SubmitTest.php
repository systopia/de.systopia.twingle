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

use Civi\API\Event\PrepareEvent;
use Civi\Core\LogManager;
use Civi\Test\Api3TestTrait;
use Civi\Api4\Address;
use Civi\Api4\Contribution;
use Civi\Api4\Group;
use Civi\Api4\GroupContact;
use Civi\Api4\LocationType;
use Civi\Api4\Membership;
use Civi\Api4\MembershipType;
use Civi\Twingle\AbstractTwingleHeadlessTestCase;
use CRM_Twingle_ExtensionUtil as E;
use Psr\Log\LoggerInterface;

/**
 * TwingleDonation.Submit API Test Case
 * This is a generic test class implemented with PHPUnit.
 *
 * @group headless
 * @covers ::civicrm_api3_twingle_donation_Submit
 */
class api_v3_TwingleDonation_SubmitTest extends AbstractTwingleHeadlessTestCase {

  use Api3TestTrait;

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
   * Test contribution date selection.
   */
  public function testContributionDate(): void {
    /** @var array{values: array{contribution: array{id: int|string, receive_date: string}}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', self::SUBMISSION);
    // Assert that booking date has been used as contribution date when configured (profile default).
    // The returned format is different depending on the CiviCRM version.
    self::assertEquals(
      new DateTime(self::BOOKING_DATE),
      new DateTime($result['values']['contribution']['receive_date'])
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
      new DateTime(self::CONFIRMATION_DATE),
      new DateTime($result['values']['contribution']['receive_date'])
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
   * Test that the submitted address of an individual uses the location type
   * configured in the profile.
   */
  public function testIndividualAddressUsesProfileLocationType(): void {
    $home_location_type_id = self::getLocationTypeId('Home');
    $profile = \CRM_Twingle_Profile::getProfileForProject(self::PROJECT_ID);
    $profile->setAttribute('location_type_id', $home_location_type_id);
    $profile->saveProfile();

    /** @var array{values: array{contact: int}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', [
      'user_firstname' => 'Erika',
      'user_lastname' => 'Mustermann',
      'user_street' => 'Musterstraße 1',
      'user_postal_code' => '12345',
      'user_city' => 'Musterstadt',
    ] + self::SUBMISSION);

    $address = Address::get(FALSE)
      ->addSelect('location_type_id', 'street_address')
      ->addWhere('contact_id', '=', $result['values']['contact'])
      ->execute()
      ->single();
    self::assertSame($home_location_type_id, $address['location_type_id']);
    self::assertSame('Musterstraße 1', $address['street_address']);
  }

  /**
   * Test that the submitted address of a company submission is stored on the
   * organization with the configured organization location type and shared
   * with the individual.
   */
  public function testCompanyAddressUsesProfileLocationType(): void {
    $home_location_type_id = self::getLocationTypeId('Home');
    $work_location_type_id = self::getLocationTypeId('Work');
    $profile = \CRM_Twingle_Profile::getProfileForProject(self::PROJECT_ID);
    $profile->setAttribute('location_type_id', $home_location_type_id);
    $profile->setAttribute('location_type_id_organisation', $work_location_type_id);
    $profile->saveProfile();

    /** @var array{values: array{contact: int, organization: int}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', [
      'user_firstname' => 'Erika',
      'user_lastname' => 'Mustermann',
      'user_company' => 'Example GmbH',
      'user_street' => 'Musterstraße 1',
      'user_postal_code' => '12345',
      'user_city' => 'Musterstadt',
    ] + self::SUBMISSION);

    $organisation_address = Address::get(FALSE)
      ->addSelect('id', 'location_type_id')
      ->addWhere('contact_id', '=', $result['values']['organization'])
      ->execute()
      ->single();
    self::assertSame($work_location_type_id, $organisation_address['location_type_id']);

    $contact_address = Address::get(FALSE)
      ->addSelect('location_type_id', 'master_id')
      ->addWhere('contact_id', '=', $result['values']['contact'])
      ->execute()
      ->single();
    self::assertSame($work_location_type_id, $contact_address['location_type_id']);
    self::assertSame($organisation_address['id'], $contact_address['master_id']);
  }

  /**
   * Test that no address is created when the submission contains no address
   * data.
   */
  public function testSubmissionWithoutAddressCreatesNoAddress(): void {
    /** @var array{values: array{contact: int}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', [
      'user_firstname' => 'Erika',
      'user_lastname' => 'Mustermann',
      'user_country' => NULL,
    ] + self::SUBMISSION);

    self::assertSame(
      0,
      Address::get(FALSE)
        ->selectRowCount()
        ->addWhere('contact_id', '=', $result['values']['contact'])
        ->execute()
        ->countMatched()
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
    /** @phpstan-var array{id: int|string} $ownerOrg */
    $ownerOrg = $this->callAPISuccess('Contact', 'create', [
      'contact_type' => 'Organization',
      'organization_name' => 'Twingle Membership Org',
    ]);
    $membership_type_id = (int) MembershipType::create(FALSE)
      ->addValue('name', 'Supporter')
      ->addValue('member_of_contact_id', (int) $ownerOrg['id'])
      ->addValue('financial_type_id', CRM_Twingle_Submission::getDonationFinancialTypeId())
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

  private static function getLocationTypeId(string $name): int {
    return (int) LocationType::get(FALSE)
      ->addSelect('id')
      ->addWhere('name', '=', $name)
      ->execute()
      ->single()['id'];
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

  /**
   * Test Person ID submission, managed option values, and identity persistence.
   */
  public function testPersonIdSubmissionAndIdentity(): void {
    /** @var array{value: string} $optionValue */
    $optionValue = civicrm_api3('OptionValue', 'getsingle', [
      'option_group_name' => 'contact_id_history_type',
      'name' => 'twingle_person_id',
    ]);
    self::assertEquals('twingle_person_id', $optionValue['value']);

    $submission = self::SUBMISSION;
    $submission['trx_id'] = 'TW_TRX_ID_1';
    $submission['person_id'] = 'P-DONOR1001';
    $submission['user_email'] = 'twingle_donor@example.org';
    $submission['user_firstname'] = 'Twingle';
    $submission['user_lastname'] = 'Donor';

    /** @var array{values: array{contact: int|string, contribution: array{id: int|string}}} $result */
    $result = civicrm_api3('TwingleDonation', 'submit', $submission);
    $contact_id = (int) $result['values']['contact'];
    self::assertNotEmpty($contact_id);

    /** @var array{values: array<int|string, array{id: int|string}>} $identitySearch */
    $identitySearch = civicrm_api3('Contact', 'findbyidentity', [
      'identifier_type' => 'twingle_person_id',
      'identifier' => 'P-DONOR1001',
    ]);
    self::assertCount(1, $identitySearch['values']);
    $foundContact = reset($identitySearch['values']);
    self::assertEquals($contact_id, (int) $foundContact['id']);
  }

  public function testPersonIdMatcherDeduplicatesContact(): void {
    $xcmConfig = CRM_Xcm_Configuration::getConfigProfile();
    $xcmConfig->setRules(['CRM_Xcm_Matcher_TwinglePersonIdMatcher']);
    $xcmConfig->store();

    $firstSubmission = self::SUBMISSION;
    $firstSubmission['trx_id'] = 'TW_TRX_FIRST';
    $firstSubmission['person_id'] = 'P-MATCH-999';
    $firstSubmission['user_email'] = 'first_donor@example.org';
    $firstSubmission['user_firstname'] = 'Original';
    $firstSubmission['user_lastname'] = 'Name';

    /** @var array{values: array{contact: int|string}} $firstResult */
    $firstResult = civicrm_api3('TwingleDonation', 'submit', $firstSubmission);
    $firstContactId = (int) $firstResult['values']['contact'];
    self::assertNotEmpty($firstContactId);

    $secondSubmission = self::SUBMISSION;
    $secondSubmission['trx_id'] = 'TW_TRX_SECOND';
    $secondSubmission['person_id'] = 'P-MATCH-999';
    $secondSubmission['user_email'] = 'different_email@example.org';
    $secondSubmission['user_firstname'] = 'Changed';
    $secondSubmission['user_lastname'] = 'Name';

    /** @var array{values: array{contact: int|string}} $secondResult */
    $secondResult = civicrm_api3('TwingleDonation', 'submit', $secondSubmission);
    $secondContactId = (int) $secondResult['values']['contact'];

    self::assertEquals($firstContactId, $secondContactId);
  }

  public function testPersonIdSubmissionLogsWarningWhenAddIdentityFails(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects(self::once())
      ->method('warning')
      ->with(
        self::matchesRegularExpression(
          '/Failed to persist twingle_person_id for contact \d+: Simulated addidentity failure/'
        ),
        self::arrayHasKey('exception')
      );

    $origChannels = NULL;
    $logRef = NULL;
    $logManager = Civi::container()->get('psr_log_manager');
    if ($logManager instanceof LogManager) {
      $logRef = new ReflectionProperty(LogManager::class, 'channels');
      $origChannels = $logRef->getValue($logManager);
      $logRef->setValue($logManager, ['default' => $logger]);
    }

    $listener = function (PrepareEvent $event): void {
      $apiRequest = $event->getApiRequest();
      if (
        is_array($apiRequest)
        && ($apiRequest['entity'] ?? NULL) === 'Contact'
        && ($apiRequest['action'] ?? NULL) === 'addidentity'
      ) {
        throw new CRM_Core_Exception('Simulated addidentity failure');
      }
    };
    Civi::dispatcher()->addListener('civi.api.prepare', $listener);

    try {
      $submission = self::SUBMISSION;
      $submission['trx_id'] = 'TW_TRX_LOG_TEST';
      $submission['person_id'] = 'P-DONORFAIL';
      $submission['user_email'] = 'twingle_log_test@example.org';
      $submission['user_firstname'] = 'Log';
      $submission['user_lastname'] = 'Tester';

      /** @var array{values: array{contact: int|string, contribution: array{id: int|string}}} $result */
      $result = civicrm_api3('TwingleDonation', 'submit', $submission);
      $contact_id = (int) $result['values']['contact'];
      self::assertNotEmpty($contact_id);

      /** @var array{first_name: string, last_name: string} $contact */
      $contact = $this->callAPISuccess('Contact', 'getsingle', ['id' => $contact_id]);
      self::assertEquals('Log', $contact['first_name']);
    }
    finally {
      Civi::dispatcher()->removeListener('civi.api.prepare', $listener);
      if ($origChannels !== NULL) {
        $logRef->setValue($logManager, $origChannels);
      }
    }
  }

}
