<?php

namespace Civi\GreenpeaceContribute\Test;

use Civi\Api4\Activity;
use Civi\Api4\ActivityContact;
use Civi\Api4\BankAccount;
use Civi\Api4\BankAccountReference;
use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\OptionGroup;
use Civi\Api4\OptionValue;
use Civi\Test\CiviEnvBuilder;
use Civi\Test\HeadlessInterface;
use Civi\Test\TransactionalInterface;

/**
 * Base class for headless greenpeace_contribute tests.
 *
 * @group headless
 */
abstract class GreenpeaceContributeTestCase extends \PHPUnit\Framework\TestCase implements HeadlessInterface, TransactionalInterface {

  public function setUpHeadless(): CiviEnvBuilder {
    return \Civi\Test::headless()
      ->install('org.project60.banking')
      // The managed "channel" field uses this option group, which the
      // extension doesn't create. It has to exist before the install.
      ->callback([self::class, 'createContactChannelOptionGroup'], 'contact_channel')
      ->installMe(__DIR__)
      ->callback(fn() => \CRM_Core_BAO_ConfigSetting::enableComponent('CiviCampaign'), 'CiviCampaign')
      ->apply();
  }

  public static function createContactChannelOptionGroup(): void {
    OptionGroup::create(FALSE)
      ->addValue('name', 'contact_channel')
      ->addValue('title', 'Channel')
      ->execute();
    foreach (['F2F', 'Web'] as $name) {
      OptionValue::create(FALSE)
        ->addValue('option_group_id:name', 'contact_channel')
        ->addValue('name', $name)
        ->addValue('label', $name)
        ->addValue('value', $name)
        ->execute();
    }
  }

  public function tearDown(): void {
    \CRM_Core_Session::singleton()->set('userID', NULL);
    \CRM_Core_Config::singleton()->userPermissionClass->permissions = NULL;
    unset($_SERVER['HTTP_REFERER']);
    parent::tearDown();
  }

  /**
   * Log in as a new contact with only these permissions.
   */
  protected function logIn(array $permissions): int {
    $contactId = $this->createContact('User');
    \CRM_Core_Session::singleton()->set('userID', $contactId);
    \CRM_Core_Config::singleton()->userPermissionClass->permissions = $permissions;
    return $contactId;
  }

  protected function createContact(string $lastName = 'Donor'): int {
    return Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Test')
      ->addValue('last_name', $lastName)
      ->execute()
      ->single()['id'];
  }

  protected function createContribution(int $contactId, array $values = []): int {
    return Contribution::create(FALSE)
      ->setValues($values + [
        'contact_id' => $contactId,
        'financial_type_id:name' => 'Donation',
        'total_amount' => 10,
        'receive_date' => '2026-01-15 10:00:00',
        'contribution_status_id:name' => 'Pending',
      ])
      ->execute()
      ->single()['id'];
  }

  protected function createBankAccount(?int $contactId, string $iban): int {
    $bankAccountId = BankAccount::create(FALSE)
      ->addValue('contact_id', $contactId)
      ->addValue('description', 'Test account')
      ->addValue('created_date', 'now')
      ->addValue('modified_date', 'now')
      ->execute()
      ->single()['id'];
    BankAccountReference::create(FALSE)
      ->addValue('ba_id', $bankAccountId)
      ->addValue('reference', $iban)
      ->addValue('reference_type_id', OptionValue::get(FALSE)
        ->addSelect('id')
        ->addWhere('option_group_id:name', '=', 'civicrm_banking.reference_types')
        ->addWhere('name', '=', 'IBAN')
        ->execute()
        ->single()['id'])
      ->execute();
    return $bankAccountId;
  }

  /**
   * All Contribution activities of a contribution, test activities included.
   */
  protected function getContributionActivities(int $contributionId): array {
    $activities = (array) Activity::get(FALSE)
      ->addSelect('*', 'status_id:name')
      ->addWhere('source_record_id', '=', $contributionId)
      ->addWhere('activity_type_id:name', '=', 'Contribution')
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->execute();
    foreach ($activities as &$activity) {
      $activity['source_contact_id'] = $this->getActivityContactIds($activity['id'], 'Activity Source');
      $activity['target_contact_id'] = $this->getActivityContactIds($activity['id'], 'Activity Targets');
    }
    unset($activity);
    return $activities;
  }

  private function getActivityContactIds(int $activityId, string $recordType): array {
    return ActivityContact::get(FALSE)
      ->addWhere('activity_id', '=', $activityId)
      ->addWhere('record_type_id:name', '=', $recordType)
      ->execute()
      ->column('contact_id');
  }

  protected function getContributionActivity(int $contributionId): array {
    $activities = $this->getContributionActivities($contributionId);
    $this->assertCount(1, $activities, 'Expected exactly one Contribution activity');
    return reset($activities);
  }

}
