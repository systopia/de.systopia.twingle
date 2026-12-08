<?php
/*------------------------------------------------------------+
| SYSTOPIA Twingle Integration                                |
| Copyright (C) 2018 SYSTOPIA                                 |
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

use CRM_Twingle_ExtensionUtil as E;

/**
 * TwingleDonation.Endrecurring API specification (optional)
 * This is used for documentation and validation.
 *
 * @param array<string, array<string, mixed>> $params description of fields supported by this API call
 *
 * @return void
 *
 * @see http://wiki.civicrm.org/confluence/display/CRMDOC/API+Architecture+Standards
 */
function _civicrm_api3_twingle_donation_endrecurring_spec(&$params) {
  $params['project_id'] = [
    'name' => 'project_id',
    'title' => E::ts('Project ID'),
    'type' => CRM_Utils_Type::T_STRING,
    'api.required' => 1,
    'description' => E::ts('The Twingle project ID.'),
  ];
  $params['trx_id'] = [
    'name' => 'trx_id',
    'title' => E::ts('Transaction ID'),
    'type' => CRM_Utils_Type::T_STRING,
    'api.required' => 1,
    'description' => E::ts('The unique transaction ID of the donation'),
  ];
  $params['person_id'] = [
    'name' => 'person_id',
    'title' => E::ts('Person ID'),
    'type' => CRM_Utils_Type::T_STRING,
    'api.required' => 0,
    'description' => E::ts('Unique Person ID'),
  ];
  $params['ended_at'] = [
    'name'         => 'ended_at',
    'title'        => E::ts('Ended at'),
    'type'         => CRM_Utils_Type::T_INT,
    'api.required' => 1,
    'description'  => E::ts('The date when the recurring donation was ended, format: YmdHis.'),
  ];
}

/**
 * TwingleDonation.Endrecurring API
 *
 * @phpstan-param array{
 *    ended_at: string,
 *    project_id: string,
 *    trx_id: string,
 *    person_id?: string,
 *  } $params
 * @return array<string, mixed> API result descriptor
 * @see civicrm_api3_create_success
 * @see civicrm_api3_create_error
 */
// phpcs:disable Generic.Metrics.CyclomaticComplexity.TooHigh
function civicrm_api3_twingle_donation_endrecurring($params) {
// phpcs:enable
  // Log call if debugging is enabled within civicrm.settings.php.
  if (defined('TWINGLE_API_LOGGING') && TWINGLE_API_LOGGING) {
    Civi::log()->debug('TwingleDonation.Endrecurring: ' . json_encode($params, JSON_PRETTY_PRINT));
  }

  try {
    // Validate date for parameter "ended_at".
    if (FALSE === DateTime::createFromFormat('YmdHis', $params['ended_at'])) {
      throw new CRM_Core_Exception(
        E::ts('Invalid date for parameter "ended_at".'),
        'invalid_format'
      );
    }

    $profile = CRM_Twingle_Profile::getProfileForProject($params['project_id']);
    /** @phpstan-var array{id: int, contact_id: int, payment_instrument_id: string} $contribution */
    $contribution = civicrm_api3('ContributionRecur', 'getsingle', [
      'trxn_id' => $profile->getTransactionID($params['trx_id']),
    ]);

    // Persist Person ID via IdentityTracker if provided.
    if (
      isset($params['person_id'], $contribution['contact_id'])
      && $params['person_id'] !== ''
      && (int) $contribution['contact_id'] !== 0
    ) {
      try {
        civicrm_api3('Contact', 'addidentity', [
          'contact_id' => (int) $contribution['contact_id'],
          'identifier_type' => 'twingle_person_id',
          'identifier' => $params['person_id'],
        ]);
      }
      catch (CRM_Core_Exception $exception) {
        Civi::log()->warning(
          sprintf(
            '%s: Failed to persist twingle_person_id for contact %d: %s',
            E::LONG_NAME,
            (int) $contribution['contact_id'],
            $exception->getMessage()
          ),
          ['exception' => $exception]
        );
      }
    }

    // End SEPA mandate (which ends the associated recurring contribution) or
    // recurring contributions.
    if (
      CRM_Twingle_Submission::civiSepaEnabled()
        && CRM_Twingle_Tools::isSDD($contribution['payment_instrument_id'])
    ) {
      // END SEPA MANDATE
      $mandate = CRM_Twingle_Tools::getMandateFor((int) $contribution['id']);
      if (!isset($mandate)) {
        throw new CRM_Core_Exception(
            E::ts('SEPA Mandate for recurring contribution [%1 not found.', [1 => $contribution['id']]),
            'api_error'
        );
      }

      $mandate_id = (int) $mandate['id'];
      $end_date = date_create_from_format('YmdHis', $params['ended_at']);
      if (FALSE !== $end_date) {
        // Mandates can not be terminated in the past:
        $end_date = date('Ymd', max(
            time(),
            $end_date->getTimestamp()));
      }
      else {
        // end date couldn't be parsed, use 'now'
        $end_date = date('Ymd');
      }

      // verify that the mandate has not been terminated in the past
      if ($mandate['status'] !== 'FRST' && $mandate['status'] !== 'RCUR') {
        throw new CRM_Core_Exception(
            E::ts('SEPA Mandate [%1] already terminated.', [1 => $mandate_id]),
            'api_error'
        );
      }

      if (!CRM_Sepa_BAO_SEPAMandate::terminateMandate(
        $mandate_id,
        $end_date,
        E::ts('Mandate closed by TwingleDonation.Endrecurring API call')
      )) {
        throw new CRM_Core_Exception(
          E::ts('Could not terminate SEPA mandate'),
          'api_error'
        );
      }
      $contribution = civicrm_api3('ContributionRecur', 'getsingle', [
        'id' => $contribution['id'],
      ]);
    }
    else {
      // END RECURRING CONTRIBUTION
      CRM_Twingle_Tools::$protection_suspended = TRUE;
      $contribution = civicrm_api3('ContributionRecur', 'create', [
        'id'                     => $contribution['id'],
        'end_date'               => $params['ended_at'],
        'contribution_status_id' => CRM_Twingle_Submission::CONTRIBUTION_STATUS_COMPLETED,
      ]);
      CRM_Twingle_Tools::$protection_suspended = FALSE;
    }

    $result = civicrm_api3_create_success($contribution);
  }
  catch (Exception $exception) {
    $result = civicrm_api3_create_error($exception->getMessage());
  }

  return $result;
}
