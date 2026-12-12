<?php

namespace Civi\GreenpeaceContribute;

use Civi\API\Event\AuthorizeEvent;
use Civi\API\Exception\UnauthorizedException;
use Civi\Api4\BankAccount;
use Civi\Api4\BankAccountReference;
use Civi\Api4\BankTransaction;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\DAOGetAction;
use Civi\Core\Event\GenericHookEvent;
use Civi\GreenpeaceContribute\Test\GreenpeaceContributeTestCase;

/**
 * Users with "access CiviContribute" can read bank accounts and the references
 * of the bank accounts they may see.
 *
 * @group headless
 */
class BankAccountPermissionsTest extends GreenpeaceContributeTestCase {

  private const IBAN = 'AT611904300234573201';

  private int $accountId;

  public function setUp(): void {
    parent::setUp();
    $this->accountId = $this->createBankAccount($this->createContact(), self::IBAN);
  }

  public function testReadWithAccessCiviContribute(): void {
    $this->logIn(['access CiviCRM', 'access CiviContribute', 'view all contacts']);

    $this->assertSame([$this->accountId], $this->getVisibleAccountIds());
    $this->assertSame([self::IBAN], $this->getVisibleIbans());
  }

  public static function readProvider(): array {
    return [
      ['BankAccount', 'get', []],
      ['BankAccount', 'autocomplete', ['input' => 'AT']],
      ['BankAccountReference', 'get', []],
    ];
  }

  /**
   * @dataProvider readProvider
   */
  public function testReadNeedsAccessCiviContribute(string $entity, string $action, array $params): void {
    $this->logIn(['access CiviCRM', 'view all contacts']);

    $this->expectException(UnauthorizedException::class);
    civicrm_api4($entity, $action, $params);
  }

  public function testOtherBankingEntitiesStayRestricted(): void {
    $this->logIn(['access CiviCRM', 'access CiviContribute', 'view all contacts']);

    $this->expectException(UnauthorizedException::class);
    BankTransaction::get()->execute();
  }

  public static function writeProvider(): array {
    $calls = [];
    foreach (['BankAccount', 'BankAccountReference'] as $entity) {
      $calls["$entity.create"] = [$entity, 'create', ['values' => ['id' => 1]]];
      $calls["$entity.save"] = [$entity, 'save', ['records' => [['id' => 1]]]];
      $calls["$entity.update"] = [$entity, 'update', ['where' => [['id', '>', 0]], 'values' => ['id' => 1]]];
      $calls["$entity.delete"] = [$entity, 'delete', ['where' => [['id', '>', 0]]]];
    }
    return $calls;
  }

  /**
   * @dataProvider writeProvider
   */
  public function testWriteNeedsAdministerCiviCrm(string $entity, string $action, array $params): void {
    $this->logIn(['access CiviCRM', 'access CiviContribute', 'view all contacts', 'edit all contacts']);

    $this->expectException(UnauthorizedException::class);
    civicrm_api4($entity, $action, $params);
  }

  public function testReferencesOfHiddenContactsAreHidden(): void {
    $userId = $this->logIn(['access CiviCRM', 'access CiviContribute', 'view my contact']);
    $ownAccountId = $this->createBankAccount($userId, 'AT483200000012345864');

    $this->assertSame([$ownAccountId], $this->getVisibleAccountIds());
    $this->assertSame(['AT483200000012345864'], $this->getVisibleIbans());
  }

  /**
   * CiviBanking keeps the accounts of permanently deleted contacts, without a
   * contact.
   */
  public function testReferencesWithoutContactNeedAccessToDeletedContacts(): void {
    $this->createBankAccount(NULL, 'AT483200000012345864');
    $permissions = ['access CiviCRM', 'access CiviContribute', 'view all contacts'];

    $this->logIn($permissions);
    $this->assertNotContains('AT483200000012345864', $this->getVisibleIbans());

    $this->logIn([...$permissions, 'access deleted contacts']);
    $this->assertContains('AT483200000012345864', $this->getVisibleIbans());
  }

  public static function permissionsProvider(): array {
    return [
      "core's fallback" => [['administer CiviCRM'], TRUE],
      'declared by CiviBanking' => [['access CiviBanking'], FALSE],
      'fallback plus another permission' => [['administer CiviCRM', 'access CiviBanking'], FALSE],
      'no permission needed' => [[], FALSE],
    ];
  }

  /**
   * @dataProvider permissionsProvider
   */
  public function testAccessIsOnlyGrantedInPlaceOfTheFallback(array $permissions, bool $isGranted): void {
    $userId = $this->logIn(['access CiviCRM', 'access CiviContribute', 'view all contacts']);
    foreach (['BankAccount', 'BankAccountReference'] as $entity) {
      $event = new AuthorizeEvent(NULL, $this->createRequest($entity, $permissions), \Civi::service('civi_api_kernel'), $userId);

      (new BankAccountPermissions())->onApiAuthorize($event);

      $this->assertSame($isGranted ? TRUE : NULL, $event->isAuthorized(), $entity);
    }
  }

  /**
   * @dataProvider permissionsProvider
   */
  public function testReferencesAreOnlyLimitedInPlaceOfTheFallback(array $permissions, bool $isLimited): void {
    $this->logIn(['access CiviCRM', 'access CiviContribute']);
    $request = $this->createRequest('BankAccountReference', $permissions);
    $listener = new class ($request) extends BankAccountPermissions {

      public function __construct(private AbstractAction $request) {
      }

      protected function createReferenceRequest(): AbstractAction {
        return $this->request;
      }

    };
    $clauses = [];
    $event = GenericHookEvent::create(['entity' => 'BankAccountReference', 'clauses' => &$clauses]);

    $listener->onSelectWhereClause($event);

    $this->assertSame($isLimited, !empty($clauses['ba_id']));
  }

  /**
   * A get request for an entity that declares these permissions.
   */
  private function createRequest(string $entity, array $permissions): AbstractAction {
    $request = new class ($entity, 'get') extends DAOGetAction {

      public array $declaredPermissions;

      public function getPermissions() {
        return $this->declaredPermissions;
      }

    };
    $request->declaredPermissions = $permissions;
    return $request;
  }

  private function getVisibleAccountIds(): array {
    return BankAccount::get()->addSelect('id')->execute()->column('id');
  }

  private function getVisibleIbans(): array {
    return BankAccountReference::get()->addSelect('reference')->execute()->column('reference');
  }

}
