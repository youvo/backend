<?php

namespace Drupal\youvo_lettermint\Plugin\ManagerRule;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\manager\Attribute\ManagerRule;
use Drupal\manager\Plugin\ManagerRule\ManagerRuleBase;
use Drupal\manager\Plugin\ManagerRule\RuleCategory;
use Drupal\manager\Plugin\ManagerRule\RuleSeverity;
use Drupal\projects\ProjectInterface;
use Drupal\youvo_lettermint\Service\MailHealth;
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
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, ...$defaults): static {
    $instance = parent::create($container, ...$defaults);
    $instance->mailHealth = $container->get('youvo_lettermint.mail_health');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function applies(ProjectInterface $project): bool {
    return $this->mailHealth->problem($project->getOwner()->getEmail()) !== NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function text(ProjectInterface $project): TranslatableMarkup {
    $problem = $this->mailHealth->problem($project->getOwner()->getEmail());
    return $this->t('Mails to the organization do not arrive: @problem', ['@problem' => $problem]);
  }

}
