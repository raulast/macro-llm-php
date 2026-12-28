<?php

declare(strict_types=1);

namespace MacroLLM\Message;

use MacroLLM\Exception\InvalidGenerationOptionsException;

/**
 * Server-side web search tool (odd/tasks/model-capabilities.md S4/L4: Anthropic `web_search_20250305`,
 * Gemini `google_search`). `$allowedDomains`/`$blockedDomains` are mutually exclusive — Anthropic 400s
 * if both are set, so that is refused here before anything is sent. `$userLocation` mirrors Anthropic's
 * `user_location` (`type: "approximate"` is implicit, never a field here); Gemini has no equivalent and
 * silently ignores it.
 */
final readonly class WebSearch
{
    /** @param list<string> $allowedDomains @param list<string> $blockedDomains */
    public function __construct(
        public ?int $maxUses = null,
        public array $allowedDomains = [],
        public array $blockedDomains = [],
        public ?array $userLocation = null,
    ) {
        if ($maxUses !== null && $maxUses < 1) {
            throw new InvalidGenerationOptionsException(sprintf('WebSearch maxUses must be at least 1, got %d.', $maxUses));
        }

        if ($allowedDomains !== [] && $blockedDomains !== []) {
            throw new InvalidGenerationOptionsException(
                'WebSearch allowedDomains and blockedDomains are mutually exclusive (Anthropic rejects both with a 400).',
            );
        }

        if ($userLocation !== null) {
            $known = ['city', 'region', 'country', 'timezone'];
            $given = array_intersect_key($userLocation, array_flip($known));
            if ($given === []) {
                throw new InvalidGenerationOptionsException(
                    'WebSearch userLocation must carry at least one of: city, region, country, timezone.',
                );
            }
        }
    }
}
