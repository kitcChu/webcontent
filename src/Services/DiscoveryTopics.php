<?php

namespace Kit\WebContent\Services;

use Kit\WebContent\Models\Setting;

/**
 * The subjects the agent researches to propose brand-new pages.
 *
 * Editable from the review page (stored in webcontent_settings). Until the
 * owner saves something there, the value comes from
 * config('webcontent.agent.discovery_topics') / WEBCONTENT_DISCOVERY_TOPICS.
 */
class DiscoveryTopics
{
    public const KEY = 'discovery_topics';

    public const MAX_TOPICS = 20;

    public const MAX_CHARS = 200;

    /** @return array<int, string> */
    public function all(): array
    {
        return $this->normalize(Setting::get(self::KEY, $this->default()));
    }

    /** @return array<int, string> */
    public function default(): array
    {
        return $this->normalize(config('webcontent.agent.discovery_topics', []));
    }

    /** Where the live value comes from. */
    public function source(): string
    {
        return Setting::has(self::KEY) ? 'database' : 'config';
    }

    /** @param array<int, mixed>|string $topics */
    public function save(array|string $topics): array
    {
        $topics = $this->normalize($topics);

        Setting::put(self::KEY, $topics);

        return $topics;
    }

    public function reset(): void
    {
        Setting::forget(self::KEY);
    }

    /**
     * Accepts a list or a newline/comma separated text; trims, drops blanks
     * and duplicates, caps length and count.
     *
     * @param mixed $topics
     * @return array<int, string>
     */
    public function normalize(mixed $topics): array
    {
        if (is_string($topics)) {
            $topics = preg_split('/[\r\n,]+/', $topics) ?: [];
        }

        $list = [];

        foreach ((array) $topics as $topic) {
            if (!is_scalar($topic)) {
                continue;
            }

            $topic = trim((string) $topic);

            if ($topic === '') {
                continue;
            }

            $list[mb_strtolower($topic)] = mb_substr($topic, 0, self::MAX_CHARS);
        }

        return array_slice(array_values($list), 0, self::MAX_TOPICS);
    }
}
