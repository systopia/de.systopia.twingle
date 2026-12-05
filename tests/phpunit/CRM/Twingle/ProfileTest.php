<?php

declare(strict_types = 1);

use Civi\Twingle\AbstractTwingleHeadlessTestCase;

/**
 * @group headless
 * @covers CRM_Twingle_Profile::paymentInstruments
 */
class CRM_Twingle_ProfileTest extends AbstractTwingleHeadlessTestCase {

  public function testWeroPaymentInstrumentIsAvailableForProfileMapping(): void {
    $payment_instruments = CRM_Twingle_Profile::paymentInstruments();

    self::assertArrayHasKey('pi_wero', $payment_instruments);
    self::assertSame('Wero', $payment_instruments['pi_wero']);
  }

}
