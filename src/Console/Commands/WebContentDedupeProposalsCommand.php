<?php

namespace Kit\WebContent\Console\Commands;

use Illuminate\Console\Command;
use Kit\WebContent\Models\ContentProposal;
use Kit\WebContent\Services\TopicSimilarity;

/**
 * Collapse pending "add" proposals that cover the same topic under different
 * wordings: keeps the most confident one per topic cluster and rejects the
 * rest. Dry-run by default; --apply writes. Re-runs are no-ops.
 */
class WebContentDedupeProposalsCommand extends Command
{
    protected $signature = 'webcontent:dedupe-proposals
        {--apply : Reject the redundant proposals (default: dry run)}
        {--threshold= : Similarity threshold 0-1 (default 0.5)}';

    protected $description = 'Reject pending "add" proposals that duplicate another proposal on the same topic (fuzzy slug/title match)';

    public function handle(): int
    {
        $threshold = $this->option('threshold') !== null
            ? (float) $this->option('threshold')
            : TopicSimilarity::DEFAULT_THRESHOLD;

        $pending = ContentProposal::query()
            ->where('action', ContentProposal::ACTION_ADD)
            ->where('status', ContentProposal::STATUS_PENDING)
            ->orderByDesc('confidence')
            ->orderBy('id')
            ->get();

        /** @var array<int, ContentProposal> $kept */
        $kept = [];
        /** @var array<int, array{keep: ContentProposal, drop: ContentProposal}> $drops */
        $drops = [];

        foreach ($pending as $proposal) {
            $duplicateOf = null;

            foreach ($kept as $keeper) {
                if (TopicSimilarity::isSameTopic(
                    (string) $proposal->slug, $proposal->title,
                    (string) $keeper->slug, $keeper->title,
                    $threshold,
                )) {
                    $duplicateOf = $keeper;
                    break;
                }
            }

            if ($duplicateOf) {
                $drops[] = ['keep' => $duplicateOf, 'drop' => $proposal];
            } else {
                $kept[] = $proposal;
            }
        }

        $this->info(sprintf(
            'Pending "add" proposals: %d → %d distinct topic(s); %d redundant.',
            $pending->count(),
            count($kept),
            count($drops),
        ));

        foreach ($drops as $d) {
            $this->line(sprintf(
                '  ✗ #%-3d %-45s  (duplicate of #%d %s)',
                $d['drop']->id,
                $d['drop']->slug,
                $d['keep']->id,
                $d['keep']->slug,
            ));
        }

        foreach ($kept as $k) {
            $this->line(sprintf('  ✓ #%-3d %-45s  keep', $k->id, $k->slug));
        }

        if ($drops === []) {
            return self::SUCCESS;
        }

        if (!$this->option('apply')) {
            $this->warn('Dry run — re-run with --apply to reject the redundant proposals.');

            return self::SUCCESS;
        }

        foreach ($drops as $d) {
            $d['drop']->reject();
        }

        $this->info(sprintf('Rejected %d redundant proposal(s).', count($drops)));

        return self::SUCCESS;
    }
}
