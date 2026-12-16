<?php

declare(strict_types=1);

namespace OCA\Epistola\Template;

use OCA\Epistola\Epistola\Model\Template;
use OCA\Epistola\Epistola\Model\TemplateRelease;

/**
 * Which release Epistola will render, so the app reads the right data contract
 * (contract: `environmentKey` on a generation request).
 *
 * With an environment, a draft deployed to it renders live; otherwise the highest
 * release it serves. Without one, the highest release. A template with nothing to
 * render is not offered.
 */
final class ReleaseSelector {
	public static function select(Template $template, ?string $environment): ?TemplateRelease {
		if ($environment !== null) {
			foreach ($template->releases as $release) {
				if ($release->draft) {
					return $release;
				}
			}
		}
		$highest = null;
		foreach ($template->releases as $release) {
			if ($release->draft || $release->version === null) {
				continue;
			}
			if ($highest === null || version_compare($release->version, (string)$highest->version, '>')) {
				$highest = $release;
			}
		}
		return $highest;
	}
}
