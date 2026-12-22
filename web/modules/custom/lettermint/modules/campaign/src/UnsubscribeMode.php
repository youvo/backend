<?php

namespace Drupal\lettermint_campaign;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Who handles the unsubscribe of a campaign mail, the setting "unsubscribe".
 *
 * Own: the site sends the one-click List-Unsubscribe headers with its own
 * URL. Hosted: the site sends no list headers, so Lettermint adds its hosted
 * unsubscribe link and headers to a broadcast without an unsubscribe link.
 */
enum UnsubscribeMode: string {

  case Own = 'own';
  case Hosted = 'hosted';

  /**
   * Gets the label of the mode for the settings form.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      static::Own => new TranslatableMarkup("This site's one-click unsubscribe"),
      static::Hosted => new TranslatableMarkup("Lettermint's hosted unsubscribe page"),
    };
  }

}
