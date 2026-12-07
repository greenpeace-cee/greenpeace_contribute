<?php

namespace Civi\GreenpeaceContribute;

use Civi\Api4\Campaign;
use Civi\Api4\Contribution;
use Civi\GreenpeaceContribute\Test\GreenpeaceContributeTestCase;

/**
 * Every contribution except test and template contributions has one
 * Contribution activity, whatever its status.
 *
 * @group headless
 */
class ContributionActivityTest extends GreenpeaceContributeTestCase {

  public static function contributionStatusProvider(): array {
    return [
      'Completed' => ['Completed', 'Completed'],
      'Cancelled' => ['Cancelled', 'Completed'],
      'Failed' => ['Failed', 'Completed'],
      'Refunded' => ['Refunded', 'Completed'],
      'Chargeback' => ['Chargeback', 'Completed'],
      'Pending refund' => ['Pending refund', 'Completed'],
      'Pending' => ['Pending', 'Scheduled'],
      'In Progress' => ['In Progress', 'Scheduled'],
    ];
  }

  /**
   * @dataProvider contributionStatusProvider
   */
  public function testCreateAddsActivity(string $contributionStatus, string $activityStatus): void {
    $this->addInProgressStatus();
    $contactId = $this->createContact();
    $campaignId = $this->createCampaign();
    $contributionId = $this->createContribution($contactId, [
      'contribution_status_id:name' => $contributionStatus,
      'receive_date' => '2026-01-15 10:00:00',
      'campaign_id' => $campaignId,
    ]);

    $activity = $this->getContributionActivity($contributionId);
    $this->assertSame($activityStatus, $activity['status_id:name']);
    $this->assertSame('2026-01-15 10:00:00', $activity['activity_date_time']);
    $this->assertSame($campaignId, $activity['campaign_id']);
    $this->assertFalse($activity['is_test']);
    $this->assertSame([$contactId], $activity['source_contact_id']);
    $this->assertSame([], $activity['target_contact_id']);
  }

  public function testPaymentsUpdateActivity(): void {
    $contributionId = $this->createContribution($this->createContact(), ['total_amount' => 100]);
    $activity = $this->getContributionActivity($contributionId);
    $this->assertSame('Scheduled', $activity['status_id:name']);
    $activityId = $activity['id'];

    $this->pay($contributionId, 40);
    $this->assertSame('Partially paid', $this->getContributionStatus($contributionId));
    $activity = $this->getContributionActivity($contributionId);
    $this->assertSame($activityId, $activity['id']);
    $this->assertSame('Completed', $activity['status_id:name']);

    $this->pay($contributionId, 60);
    $this->assertSame('Completed', $this->getContributionStatus($contributionId));
    $activity = $this->getContributionActivity($contributionId);
    $this->assertSame($activityId, $activity['id']);
    $this->assertSame('Completed', $activity['status_id:name']);
  }

  /**
   * Direct debit batches move contributions to "In Progress" with SQL when
   * they are submitted, and complete them through API3.
   */
  public function testCompletingInProgressContributionUpdatesActivity(): void {
    $this->addInProgressStatus();
    $contributionId = $this->createContribution($this->createContact());
    $activityId = $this->getContributionActivity($contributionId)['id'];
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution SET contribution_status_id = %1 WHERE id = %2', [
      1 => [\CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', 'In Progress'), 'Integer'],
      2 => [$contributionId, 'Integer'],
    ]);

    civicrm_api3('Contribution', 'create', [
      'id' => $contributionId,
      'contribution_status_id' => 'Completed',
      'receive_date' => '20260201000000',
    ]);

    $activity = $this->getContributionActivity($contributionId);
    $this->assertSame($activityId, $activity['id']);
    $this->assertSame('Completed', $activity['status_id:name']);
    $this->assertSame('2026-02-01 00:00:00', $activity['activity_date_time']);
  }

  public function testUpdateKeepsActivityInSync(): void {
    $contactId = $this->createContact();
    $contributionId = $this->createContribution($contactId);
    $activityId = $this->getContributionActivity($contributionId)['id'];
    $campaignId = $this->createCampaign();

    Contribution::update(FALSE)
      ->addWhere('id', '=', $contributionId)
      ->addValue('receive_date', '2026-02-01 08:30:00')
      ->addValue('campaign_id', $campaignId)
      ->addValue('contribution_status_id:name', 'Cancelled')
      ->execute();

    $activity = $this->getContributionActivity($contributionId);
    $this->assertSame($activityId, $activity['id']);
    $this->assertSame('Completed', $activity['status_id:name']);
    $this->assertSame('2026-02-01 08:30:00', $activity['activity_date_time']);
    $this->assertSame($campaignId, $activity['campaign_id']);
    $this->assertSame([$contactId], $activity['source_contact_id']);
  }

  public function testRemovingCampaignClearsActivityCampaign(): void {
    $contributionId = $this->createContribution($this->createContact(), [
      'campaign_id' => $this->createCampaign(),
    ]);

    Contribution::update(FALSE)
      ->addWhere('id', '=', $contributionId)
      ->addValue('campaign_id', NULL)
      ->execute();

    $this->assertNull($this->getContributionActivity($contributionId)['campaign_id']);
  }

  public function testChangingDonorMovesSourceContact(): void {
    $contributionId = $this->createContribution($this->createContact());
    $newContactId = $this->createContact('Other');

    Contribution::update(FALSE)
      ->addWhere('id', '=', $contributionId)
      ->addValue('contact_id', $newContactId)
      ->execute();

    $activity = $this->getContributionActivity($contributionId);
    $this->assertSame([$newContactId], $activity['source_contact_id']);
    $this->assertSame([], $activity['target_contact_id']);
  }

  public function testLoggedInUserIsSourceAndDonorIsTarget(): void {
    $userId = $this->createContact('User');
    \CRM_Core_Session::singleton()->set('userID', $userId);
    $contactId = $this->createContact();
    $contributionId = $this->createContribution($contactId);

    $activity = $this->getContributionActivity($contributionId);
    $this->assertSame([$userId], $activity['source_contact_id']);
    $this->assertSame([$contactId], $activity['target_contact_id']);

    $newContactId = $this->createContact('Other');

    Contribution::update(FALSE)
      ->addWhere('id', '=', $contributionId)
      ->addValue('contact_id', $newContactId)
      ->execute();

    $activity = $this->getContributionActivity($contributionId);
    $this->assertSame([$userId], $activity['source_contact_id']);
    $this->assertSame([$newContactId], $activity['target_contact_id']);
  }

  public function testTemplateContributionHasNoActivity(): void {
    $contributionId = $this->createContribution($this->createContact(), [
      'is_template' => TRUE,
      'contribution_status_id:name' => 'Template',
    ]);
    Contribution::update(FALSE)
      ->addWhere('id', '=', $contributionId)
      ->addValue('total_amount', 20)
      ->execute();

    $this->assertSame([], $this->getContributionActivities($contributionId));
  }

  public function testPendingTestContributionHasNoActivity(): void {
    $contributionId = $this->createContribution($this->createContact(), ['is_test' => TRUE]);
    $this->assertSame([], $this->getContributionActivities($contributionId));
  }

  public function testDeleteRemovesActivity(): void {
    $contributionId = $this->createContribution($this->createContact());
    $this->getContributionActivity($contributionId);

    Contribution::delete(FALSE)
      ->addWhere('id', '=', $contributionId)
      ->execute();

    $this->assertSame([], $this->getContributionActivities($contributionId));
  }

  /**
   * The activity is found by contribution ID and type name, as an API3
   * getvalue that expects exactly one match.
   */
  public function testActivityLookupByContributionWithApi3(): void {
    $contribution = civicrm_api3('Contribution', 'create', [
      'contact_id' => $this->createContact(),
      'financial_type_id' => 'Donation',
      'total_amount' => 10,
      'contribution_status_id' => 'Failed',
      'receive_date' => '20260115100000',
    ]);

    $activityId = civicrm_api3('Activity', 'getvalue', [
      'return' => 'id',
      'activity_type_id' => 'Contribution',
      'source_record_id' => $contribution['id'],
    ]);
    $this->assertEquals($this->getContributionActivity($contribution['id'])['id'], $activityId);
  }

  /**
   * Fresh installs only have "In Progress" as a status of recurring
   * contributions. Direct debit processing adds it for contributions.
   */
  private function addInProgressStatus(): void {
    \CRM_Core_BAO_OptionValue::ensureOptionValueExists([
      'option_group_id' => 'contribution_status',
      'name' => 'In Progress',
      'value' => 5,
      'label' => 'In Progress',
      'is_active' => TRUE,
      'component_id' => 'CiviContribute',
    ]);
  }

  private function pay(int $contributionId, float $amount): void {
    civicrm_api3('Payment', 'create', [
      'contribution_id' => $contributionId,
      'total_amount' => $amount,
      'payment_instrument_id' => 'Cash',
    ]);
  }

  private function getContributionStatus(int $contributionId): string {
    return Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name')
      ->addWhere('id', '=', $contributionId)
      ->execute()
      ->single()['contribution_status_id:name'];
  }

  private function createCampaign(): int {
    return Campaign::create(FALSE)
      ->addValue('title', 'Test Campaign')
      ->addValue('name', 'test_campaign_' . uniqid())
      ->execute()
      ->single()['id'];
  }

}
