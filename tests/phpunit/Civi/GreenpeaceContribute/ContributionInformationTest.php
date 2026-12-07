<?php

namespace Civi\GreenpeaceContribute;

use Civi\Api4\Contribution;
use Civi\Api4\File;
use Civi\GreenpeaceContribute\Test\GreenpeaceContributeTestCase;

/**
 * The contribution_information custom fields: written through API3 and API4,
 * read through the APIs and the custom value table directly.
 *
 * @group headless
 */
class ContributionInformationTest extends GreenpeaceContributeTestCase {

  /**
   * Bank account fields are found by field and group name and written as
   * custom_N with API3.
   */
  public function testBankAccountFieldsWithApi3(): void {
    $contactId = $this->createContact();
    $donorAccountId = $this->createBankAccount($contactId, 'AT611904300234573201');
    $gpAccountId = $this->createBankAccount($this->createContact('Organization'), 'AT483200000012345864');
    $refundAccountId = $this->createBankAccount($contactId, 'AT022011100000000000');
    $fromBa = civicrm_api3('CustomField', 'getvalue', [
      'return' => 'id',
      'name' => 'from_ba',
      'custom_group_id' => 'contribution_information',
    ]);
    $toBa = civicrm_api3('CustomField', 'get', [
      'name' => 'to_ba',
      'custom_group_id' => 'contribution_information',
      'return' => 'id',
    ])['id'];
    $refundAccount = civicrm_api3('CustomField', 'getvalue', [
      'return' => 'id',
      'name' => 'refund_account',
      'custom_group_id' => 'contribution_information',
    ]);

    $contribution = civicrm_api3('Contribution', 'create', [
      'contact_id' => $contactId,
      'financial_type_id' => 'Donation',
      'total_amount' => 10,
      'contribution_status_id' => 'Completed',
      "custom_{$toBa}" => $gpAccountId,
    ]);
    civicrm_api3('Contribution', 'create', [
      'id' => $contribution['id'],
      "custom_{$fromBa}" => $donorAccountId,
      "custom_{$refundAccount}" => $refundAccountId,
    ]);

    $row = \CRM_Core_DAO::executeQuery(
      'SELECT i.from_ba, i.to_ba, i.refund_account
       FROM civicrm_contribution c
       LEFT JOIN civicrm_value_contribution_information i ON i.entity_id = c.id
       WHERE c.id = %1',
      [1 => [$contribution['id'], 'Integer']]
    )->fetchAll()[0];
    $this->assertEquals($donorAccountId, $row['from_ba']);
    $this->assertEquals($gpAccountId, $row['to_ba']);
    $this->assertEquals($refundAccountId, $row['refund_account']);
  }

  public function testFieldsWithApi4(): void {
    $contactId = $this->createContact();
    $dialogerId = $this->createContact('Dialoger');
    $fileId = File::create(FALSE)
      ->addValue('mime_type', 'application/pdf')
      ->addValue('uri', 'contract.pdf')
      ->execute()
      ->single()['id'];
    $contributionId = $this->createContribution($contactId, [
      'contribution_information.channel' => 'F2F',
      'contribution_information.contract_number' => '123456',
      'contribution_information.contribution_file' => $fileId,
      'contribution_information.dialoger' => $dialogerId,
    ]);

    Contribution::update(FALSE)
      ->addWhere('id', '=', $contributionId)
      ->addValue('contribution_information.cancellation_costs', 7.5)
      ->addValue('contribution_information.refund_amount', 50.0)
      ->addValue('contribution_information.refund_references', 'REF-1')
      ->execute();

    $found = Contribution::get(FALSE)
      ->addSelect('contribution_information.*')
      ->addWhere('contribution_information.contract_number', '=', '123456')
      ->execute()
      ->single();
    $this->assertSame($contributionId, $found['id']);
    $this->assertSame('F2F', $found['contribution_information.channel']);
    $this->assertEquals(7.5, $found['contribution_information.cancellation_costs']);
    $this->assertEquals(50, $found['contribution_information.refund_amount']);

    $row = \CRM_Core_DAO::executeQuery(
      'SELECT cancellation_costs, refund_amount, refund_references, channel, dialoger, contribution_file, contract_number
       FROM civicrm_value_contribution_information WHERE entity_id = %1',
      [1 => [$contributionId, 'Integer']]
    )->fetchAll()[0];
    $this->assertEquals([
      'cancellation_costs' => '7.50',
      'refund_amount' => '50.00',
      'refund_references' => 'REF-1',
      'channel' => 'F2F',
      'dialoger' => (string) $dialogerId,
      'contribution_file' => (string) $fileId,
      'contract_number' => '123456',
    ], $row);
  }

}
