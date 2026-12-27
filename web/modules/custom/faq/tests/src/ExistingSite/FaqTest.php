<?php

namespace Drupal\Tests\faq\ExistingSite;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\faq\Entity\Faq;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests FAQ administration with the site's configured roles.
 */
#[Group('faq')]
class FaqTest extends ExistingSiteBase {

  /**
   * Configurators can maintain FAQs; ordinary readers cannot.
   */
  public function testAdministration(): void {
    $guest = new AnonymousUserSession();
    $reader = $this->createUser();
    $configurator = $this->createUser();
    $configurator->addRole('configurator')->save();
    $access = $this->container->get('access_manager');
    foreach (['entity.faq.collection', 'entity.faq.add_form'] as $route) {
      $this->assertTrue($access->checkNamedRoute($route, [], $configurator));
      $this->assertFalse($access->checkNamedRoute($route, [], $reader));
      $this->assertFalse($access->checkNamedRoute($route, [], $guest));
    }

    $this->drupalLogin($configurator);
    $this->drupalGet('/admin/content/faq/add');
    $question = 'How can I join ' . $this->randomMachineName() . '?';
    $this->submitForm([
      'question[0][value]' => $question,
      'answer[0][value]' => 'Register online.',
      'category[0][value]' => 'Registration',
      'scope' => 'creative',
    ], 'edit-submit');

    $storage = $this->container->get('entity_type.manager')->getStorage('faq');
    $entries = $storage->loadByProperties(['question' => $question]);
    $faq = reset($entries);
    $this->assertInstanceOf(Faq::class, $faq);
    $this->markEntityForCleanup($faq);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->addressEquals('/admin/content/faq');
    $this->assertSame('Register online.', $faq->get('answer')->value);
    $this->assertSame('Registration', $faq->get('category')->value);
    $this->assertSame('creative', $faq->get('scope')->value);
    $this->assertTrue($faq->access('view', $guest));
    $this->assertTrue($faq->access('view', $reader));
    foreach (['update', 'delete'] as $operation) {
      $this->assertTrue($faq->access($operation, $configurator));
      $this->assertFalse($faq->access($operation, $reader));
      $this->assertFalse($faq->access($operation, $guest));
    }

    $this->drupalGet($faq->toUrl('edit-form'));
    $this->submitForm([
      'answer[0][value]' => 'Contact our team.',
      'scope' => 'organization',
    ], 'edit-submit');
    $faq = $storage->loadUnchanged($faq->id());
    $this->assertInstanceOf(Faq::class, $faq);
    $this->assertSame('Contact our team.', $faq->get('answer')->value);
    $this->assertSame('organization', $faq->get('scope')->value);
    $this->assertTrue($faq->access('view', $guest));
    $this->assertCount(0, $faq->validate());
    $faq->set('scope', 'unknown');
    $this->assertNotEmpty($faq->validate()->getByField('scope'));
  }

}
