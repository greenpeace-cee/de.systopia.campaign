<?php

use Civi\Test;
use Civi\Test\HeadlessInterface;
use Civi\Test\TransactionalInterface;
use PHPUnit\Framework\TestCase;

/**
 * API3 CampaignTree.getids and CampaignTree.gettree.
 *
 * @group headless
 */
class api_v3_CampaignTreeTest extends TestCase implements HeadlessInterface, TransactionalInterface {

  public function setUpHeadless() {
    return Test::headless()
      ->callback(function () {
        CRM_Core_BAO_ConfigSetting::enableComponent('CiviCampaign');
      }, 'CiviCampaign')
      ->installMe(__DIR__)
      ->apply();
  }

  private function createCampaign(string $title, ?int $parentId = NULL): int {
    return (int) civicrm_api3('Campaign', 'create', ['title' => $title, 'parent_id' => $parentId])['id'];
  }

  /**
   * Root with three children, each with a child and a grandchild.
   *
   * @return int[][]
   *   Campaign IDs by level (1 = children of the root).
   */
  private function createTree(int $root): array {
    $levels = [];
    for ($i = 1; $i <= 3; $i++) {
      $parent = $root;
      for ($level = 1; $level <= 3; $level++) {
        $parent = $levels[$level][] = $this->createCampaign("{$i}-{$level}", $parent);
      }
    }
    return $levels;
  }

  /**
   * depth 0 returns the children, every further step one more level.
   */
  public function testGetIdsDepthCountsLevels(): void {
    $root = $this->createCampaign('Root');
    $levels = $this->createTree($root);

    foreach ([0 => [1], 1 => [1, 2], 2 => [1, 2, 3]] as $depth => $expectedLevels) {
      $expected = array_merge(...array_map(fn($level) => $levels[$level], $expectedLevels));
      $children = civicrm_api3('CampaignTree', 'getids', ['id' => $root, 'depth' => $depth])['children'];
      $this->assertEqualsCanonicalizing($expected, array_keys($children), "depth {$depth}");
    }
  }

  public function testGetTreeDepthCountsLevels(): void {
    $root = $this->createCampaign('Root');
    $this->createTree($root);

    $tree = json_decode(civicrm_api3('CampaignTree', 'gettree', ['id' => $root, 'depth' => 1]), TRUE);

    $this->assertEquals($root, $tree[0]['id']);
    $this->assertCount(3, $tree[0]['children']);
    foreach ($tree[0]['children'] as $child) {
      $this->assertCount(1, $child['children']);
      $this->assertArrayNotHasKey('children', $child['children'][0]);
    }
  }

  /**
   * A cycle back to the requested campaign is an error.
   */
  public function testCycleThroughCampaignIsDetected(): void {
    $a = $this->createCampaign('A');
    $b = $this->createCampaign('B', $a);
    CRM_Core_DAO::executeQuery('UPDATE civicrm_campaign SET parent_id = %1 WHERE id = %2', [
      1 => [$b, 'Integer'],
      2 => [$a, 'Integer'],
    ]);

    foreach (['getids', 'gettree'] as $action) {
      try {
        civicrm_api3('CampaignTree', $action, ['id' => $a, 'depth' => 5]);
        $this->fail("{$action} accepted a cycle");
      }
      catch (CRM_Core_Exception $e) {
        $this->assertStringContainsString('cycle detected', $e->getMessage(), $action);
      }
    }
  }

}
