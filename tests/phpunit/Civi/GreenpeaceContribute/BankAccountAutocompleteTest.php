<?php

namespace Civi\GreenpeaceContribute;

use Civi\Api4\BankAccount;
use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\GreenpeaceContribute\Test\GreenpeaceContributeTestCase;
use Civi\Test\FormTrait;
use Civi\Test\FormWrapper;

/**
 * Bank account autocompletes show the IBAN and the owner. The donor's bank
 * account field on contributions only offers the donor's accounts.
 *
 * @group headless
 */
class BankAccountAutocompleteTest extends GreenpeaceContributeTestCase {

  use FormTrait;

  private int $donorId;

  private int $donorAccountId;

  private int $otherAccountId;

  public function setUp(): void {
    parent::setUp();
    $this->donorId = $this->createContact();
    $this->donorAccountId = $this->createBankAccount($this->donorId, 'AT611904300234573201');
    $this->otherAccountId = $this->createBankAccount($this->createContact('Other'), 'AT483200000012345864');
    $this->logIn(['access CiviCRM', 'access CiviContribute', 'view all contacts', 'access all custom data']);
  }

  public function tearDown(): void {
    $_GET = $_REQUEST = [];
    parent::tearDown();
  }

  public function testResultsShowIbanAndOwner(): void {
    $results = $this->autocomplete([]);

    $this->assertSame('AT611904300234573201', $results[$this->donorAccountId]['label']);
    $displayName = Contact::get(FALSE)
      ->addWhere('id', '=', $this->donorId)
      ->execute()
      ->single()['display_name'];
    $this->assertSame(["#{$this->donorAccountId} owned by {$displayName}"], $results[$this->donorAccountId]['description']);
    $this->assertArrayHasKey($this->otherAccountId, $results);
  }

  public function testDonorAccountFieldOnlyOffersDonorAccounts(): void {
    $_SERVER['HTTP_REFERER'] = $this->contributionFormUrl($this->donorId);

    $results = $this->autocomplete($this->getCustomDataFormParams('from_ba'));

    $this->assertSame([$this->donorAccountId], array_keys($results));
  }

  public static function refererWithoutDonorProvider(): array {
    return [
      'no referer' => [NULL],
      'no query' => ['http://example.org/civicrm/contribute/add'],
      'no contact ID' => ['http://example.org/civicrm/contribute/add?reset=1&action=add&context=standalone'],
    ];
  }

  /**
   * Without a donor in the form's URL (e.g. a new contribution from the
   * menu), the field offers all accounts.
   *
   * @dataProvider refererWithoutDonorProvider
   */
  public function testDonorAccountFieldWithoutDonorOffersAllAccounts(?string $referer): void {
    if ($referer !== NULL) {
      $_SERVER['HTTP_REFERER'] = $referer;
    }

    $results = $this->autocomplete($this->getCustomDataFormParams('from_ba'));

    $this->assertArrayHasKey($this->donorAccountId, $results);
    $this->assertArrayHasKey($this->otherAccountId, $results);
  }

  public function testDonorAccountFieldOnOtherFormsOffersAllAccounts(): void {
    $_SERVER['HTTP_REFERER'] = $this->contributionFormUrl($this->donorId);

    $results = $this->autocomplete([
      'formName' => 'qf:CRM_Contribute_Form_Search',
      'fieldName' => 'Contribution.contribution_information.from_ba',
    ]);

    $this->assertArrayHasKey($this->donorAccountId, $results);
    $this->assertArrayHasKey($this->otherAccountId, $results);
  }

  public static function organizationAccountFieldProvider(): array {
    return [['to_ba'], ['refund_account']];
  }

  /**
   * The organization's account fields keep their own filter (accounts of
   * contact 1), the donor from the form doesn't apply.
   *
   * @dataProvider organizationAccountFieldProvider
   */
  public function testDonorFilterOnlyAppliesToDonorAccountField(string $fieldName): void {
    $organizationAccountId = $this->createBankAccount(1, 'AT022011100000000000');
    $_SERVER['HTTP_REFERER'] = $this->contributionFormUrl($this->donorId);

    $results = $this->autocomplete($this->getCustomDataFormParams($fieldName));

    $this->assertSame([$organizationAccountId], array_keys($results));
  }

  public static function bankAccountFieldProvider(): array {
    return [['from_ba'], ['to_ba'], ['refund_account']];
  }

  /**
   * The edit form loads the label of the stored account by ID.
   *
   * @dataProvider bankAccountFieldProvider
   */
  public function testFieldShowsStoredAccount(string $fieldName): void {
    $accountId = $this->createBankAccount(1, 'AT022011100000000000');
    $params = $this->getCustomDataFormParams($fieldName);

    $results = BankAccount::autocomplete()
      ->setFormName($params['formName'])
      ->setFieldName($params['fieldName'])
      ->setIds([$accountId])
      ->execute();

    $this->assertSame('AT022011100000000000', $results->single()['label']);
  }

  private function contributionFormUrl(int $contactId): string {
    return "http://example.org/civicrm/contact/view/contribution?reset=1&action=add&cid={$contactId}&context=contribution";
  }

  /**
   * The autocomplete parameters (form and field name) that the custom data
   * form of contributions sends for a field.
   */
  private function getCustomDataFormParams(string $fieldName): array {
    $fieldId = CustomField::get(FALSE)
      ->addWhere('custom_group_id:name', '=', 'contribution_information')
      ->addWhere('name', '=', $fieldName)
      ->execute()
      ->single()['id'];
    $wrapper = $this->getTestForm('CRM_Custom_Form_CustomDataByType', [], ['type' => 'Contribution', 'cgcount' => 1])
      ->processForm(FormWrapper::BUILT);
    // FormWrapper has no getter for the QuickForm object.
    $form = \Closure::bind(fn() => $this->form, $wrapper, FormWrapper::class)();
    return json_decode($form->getElement("custom_{$fieldId}_-1")->getAttribute('data-api-params'), TRUE);
  }

  /**
   * @return array
   *   Results keyed by bank account ID.
   */
  private function autocomplete(array $params): array {
    $action = BankAccount::autocomplete()->setInput('AT');
    if ($params) {
      $action->setFormName($params['formName'])->setFieldName($params['fieldName']);
    }
    return (array) $action->execute()->indexBy('id');
  }

}
