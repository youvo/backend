<?php

namespace Drupal\youvo_lettermint\Plugin\ManagerRule;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Service\MailHealth;
use Drupal\manager\Attribute\ManagerRule;
use Drupal\manager\Plugin\ManagerRule\ManagerRuleBase;
use Drupal\manager\Plugin\ManagerRule\RuleCategory;
use Drupal\manager\Plugin\ManagerRule\RuleSeverity;
use Drupal\projects\ProjectInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a manager rule for organization mails that do not arrive.
 */
#[ManagerRule(
  id: "mail_health",
  category: RuleCategory::Other,
  severity: RuleSeverity::Warning,
  weight: 300,
)]
class ManagerRuleMailHealth extends ManagerRuleBase {

  use StringTranslationTrait;

  /**
   * The mail health service.
   */
  protected MailHealth $mailHealth;

  /**
   * The problem found by applies(), NULL when there is none.
   */
  protected ?TranslatableMarkup $problem = NULL;

  /**
   * Creates the rule.
   */
  public static function create(ContainerInterface $container, ...$defaults): static {
    $instance = parent::create($container, ...$defaults);
    $instance->mailHealth = $container->get('lettermint.mail_health');
    return $instance;
  }

  /**
   * Checks whether mails to the project's owner have a problem.
   */
  public function applies(ProjectInterface $project): bool {

    $this->problem = NULL;
    try {
      $email = $project->getOwner()->getEmail();
    }
    catch (\Throwable) {
      return FALSE;
    }
    if ($email) {
      $this->problem = $this->mailHealth->problem($email);
    }

    return $this->problem !== NULL;
  }

  /**
   * Gets the text of the rule, with the problem found by applies().
   */
  protected function text(ProjectInterface $project): TranslatableMarkup {
    return $this->t('Mails to the organization do not arrive: @problem', [
      '@problem' => $this->problem,
    ]);
  }

}
