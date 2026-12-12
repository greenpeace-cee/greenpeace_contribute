<?php

namespace Civi\GreenpeaceContribute;

use Civi\API\Event\AuthorizeEvent;
use Civi\Api4\BankAccountReference;
use Civi\Api4\Generic\AbstractAction;
use Civi\Core\Attribute\CiviEventListener;
use Civi\Core\Event\GenericHookEvent;

/**
 * Lets users with "access CiviContribute" read bank accounts and their
 * references (IBANs) through API4, e.g. in the autocompletes of bank account
 * fields.
 *
 * CiviBanking declares no API4 permissions for these entities, so core asks for
 * "administer CiviCRM". If CiviBanking declares other permissions, they apply
 * unchanged.
 */
class BankAccountPermissions {

  private const CORE_FALLBACK = ['administer CiviCRM'];

  /**
   * Runs before core's permission check (priority -100).
   */
  #[CiviEventListener(event: 'civi.api.authorize', priority: -50)]
  public function onApiAuthorize(AuthorizeEvent $event): void {
    $request = $event->getApiRequest();
    if (
      $request instanceof AbstractAction
      && in_array($request->getEntityName(), ['BankAccount', 'BankAccountReference'], TRUE)
      && $request->getActionName() === 'get'
      && $request->getPermissions() === self::CORE_FALLBACK
      && \CRM_Core_Permission::check('access CiviContribute')
    ) {
      $event->authorize();
      $event->stopPropagation();
    }
  }

  /**
   * Limits references to the bank accounts the user may see. Core does this for
   * bank accounts through their contact, but references have no contact.
   *
   * Accounts of permanently deleted contacts stay, without a contact. Their
   * references are only visible to users with "view all contacts" and "access
   * deleted contacts". References without an account aren't limited (core allows
   * empty values in optional fields).
   */
  #[CiviEventListener(event: 'hook_civicrm_selectWhereClause')]
  public function onSelectWhereClause(GenericHookEvent $event): void {
    if (
      $event->entity === 'BankAccountReference'
      && $this->createReferenceRequest()->getPermissions() === self::CORE_FALLBACK
    ) {
      $event->clauses['ba_id'] = array_merge(
        $event->clauses['ba_id'] ?? [],
        \CRM_Utils_SQL::mergeSubquery('BankAccount')
      );
    }
  }

  protected function createReferenceRequest(): AbstractAction {
    return BankAccountReference::get();
  }

}
