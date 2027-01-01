<?php

declare(strict_types=1);

namespace RootBa\SparkInt\ViewHelpers;

use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Returns true when a news teaser contains text distinct from the article body.
 * Prevents rendering auto-duplicated teasers imported from legacy sources.
 */
final class IsDistinctTeaserViewHelper extends AbstractViewHelper
{
    public function initializeArguments(): void
    {
        $this->registerArgument('teaser', 'string', 'Teaser HTML or plain text', false, '');
        $this->registerArgument('bodytext', 'string', 'Article body HTML or plain text', false, '');
    }

    public function render(): bool
    {
        $teaser = self::normalize((string)$this->arguments['teaser']);
        $bodytext = self::normalize((string)$this->arguments['bodytext']);

        if ($teaser === '' || $bodytext === '') {
            return false;
        }

        if ($teaser === $bodytext) {
            return false;
        }

        $prefixLength = min(80, mb_strlen($teaser));
        if ($prefixLength >= 20 && str_starts_with($bodytext, mb_substr($teaser, 0, $prefixLength))) {
            return false;
        }

        if (str_starts_with($bodytext, $teaser)) {
            return false;
        }

        return true;
    }

    private static function normalize(string $value): string
    {
        $plain = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $collapsed = preg_replace('/\s+/u', ' ', $plain);
        return mb_strtolower(trim($collapsed ?? ''));
    }
}
