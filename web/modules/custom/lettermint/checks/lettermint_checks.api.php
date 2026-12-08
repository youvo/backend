<?php

/**
 * @file
 * Hooks provided by the Lettermint Checks module.
 */

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the definitions of the check scenario plugins.
 *
 * Check scenarios are LettermintCheckScenario plugins in
 * src/Plugin/LettermintCheckScenario of a module, with the
 * \Drupal\lettermint_checks\Attribute\LettermintCheckScenario attribute. They
 * implement LettermintCheckScenarioInterface, usually by extending
 * LettermintCheckScenarioBase, which supplies the settings, the webhook
 * requirements and the expected outcome of each Lettermint test address; the
 * interface names the test addresses. A scenario sends only test messages,
 * tagged "check" with the run ID, to test addresses or staff inboxes; the
 * check runner refuses any other recipient. Its expectation of each message
 * names \Drupal\lettermint\Event\LettermintWebhook cases, and each
 * processed webhook event of a check message is recorded on its run.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_lettermint_check_scenario_info_alter(array &$definitions): void {
  if (isset($definitions['my_scenario'])) {
    $definitions['my_scenario']['weight'] = 10;
  }
}

/**
 * @} End of "addtogroup hooks".
 */

/**
 * Mails of the Lettermint Checks module that a site may alter.
 *
 * By default the mail of a transactional check goes through Drupal's mail
 * manager: hook_mail_alter() for the module "lettermint_checks" and the key
 * "check.delivery" (CheckMailerInterface::KEY) can change it. The message of
 * the mail is flagged "test" and tagged with the run through
 * hook_lettermint_transactional_message_alter(); keep the recipient, because
 * the check runner accepts only its own test addresses and staff inboxes. A
 * site that sends through another mailer replaces the
 * lettermint_checks.check_mailer service with a CheckMailerInterface
 * implementation.
 */
