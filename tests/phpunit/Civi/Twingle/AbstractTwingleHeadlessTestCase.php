<?php
/*------------------------------------------------------------+
| SYSTOPIA Twingle Integration                                |
| Copyright (C) 2026 SYSTOPIA                                 |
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

namespace Civi\Twingle;

use Civi\Test\CiviEnvBuilder;
use Civi\Test\HeadlessInterface;
use Civi\Test\TransactionalInterface;
use PHPUnit\Framework\TestCase;

/**
 * Shared headless environment, so all tests reuse one CiviCRM setup.
 */
abstract class AbstractTwingleHeadlessTestCase extends TestCase implements HeadlessInterface, TransactionalInterface {

  /**
   * API version used by \Civi\Test\Api3TestTrait.
   *
   * Newer CiviCRM versions no longer declare this property in the trait, so it
   * has to be declared here. The value must stay identical to the one declared
   * in the trait of older CiviCRM versions to keep both compatible.
   *
   * @var int
   */
  protected $_apiversion = 3;

  /**
   * {@inheritDoc}
   */
  public function setUpHeadless(): CiviEnvBuilder {
    return \Civi\Test::headless()
      ->install([
        'civi_contribute',
        'civi_member',
        'de.systopia.xcm',
        'org.project60.sepa',
        'de.systopia.identitytracker',
      ])
      ->installMe(__DIR__)
      ->callback(function (): void {
        \CRM_Core_BAO_ConfigSetting::enableComponent('CiviContribute');
        \CRM_Core_BAO_ConfigSetting::enableComponent('CiviMember');
      })
      ->apply();
  }

}
