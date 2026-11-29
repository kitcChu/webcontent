<?php

namespace Kit\WebContent\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Kit\WebContent\Models\ContentProposal;
use Kit\WebContent\Services\DiscoveryTopics;
use Kit\WebContent\Services\ProposalNotifier;
use Kit\WebContent\Services\WebSearcher;

/**
 * Review page (gated like the admin editor) and the decision endpoints.
 *
 * Approve/Discard are reached through SIGNED urls (email / Telegram clicks),
 * so they deliberately do not require an authenticated session — the
 * signature and expiry are the authorization. The review index page, however,
 * sits behind the normal admin middleware + gate.
 */
class ProposalController extends Controller
{
    public function index()
    {
        $this->authorizeAdmin();

        $proposals = ContentProposal::query()
            ->whereIn('status', [ContentProposal::STATUS_PENDING, ContentProposal::STATUS_APPLIED, ContentProposal::STATUS_REJECTED])
            ->orderByDesc('created_at')
            ->paginate(25);

        $notifier = app(ProposalNotifier::class);
        $topics = app(DiscoveryTopics::class);

        return view('webcontent::proposals.index', [
            'proposals' => $proposals,
            'approveUrl' => fn ($p) => $notifier->approveUrl($p),
            'discardUrl' => fn ($p) => $notifier->discardUrl($p),
            'topics' => $topics->all(),
            'topicsSource' => $topics->source(),
            'defaultTopics' => $topics->default(),
            'searchProviders' => app(WebSearcher::class)->providers(),
            'success' => session('success'),
            'error' => session('error'),
        ]);
    }

    /**
     * Save the discovery topics edited on the review page (one per line).
     * An empty list is a deliberate choice too: it switches discovery off
     * until topics are added again or reset to the config default.
     */
    public function updateTopics(Request $request)
    {
        $this->authorizeAdmin();

        $data = $request->validate([
            'topics' => ['nullable', 'string', 'max:'.(DiscoveryTopics::MAX_TOPICS * DiscoveryTopics::MAX_CHARS + 500)],
        ]);

        $topics = app(DiscoveryTopics::class)->save((string) ($data['topics'] ?? ''));

        return redirect()->route('webcontent.proposals.index')->with('success', $topics === []
            ? 'Discovery topics cleared — the agent will not propose new pages until you add topics again.'
            : sprintf('Discovery topics saved (%d). Used on the next research run.', count($topics)));
    }

    /** Drop the stored list and go back to the WEBCONTENT_DISCOVERY_TOPICS default. */
    public function resetTopics()
    {
        $this->authorizeAdmin();
        app(DiscoveryTopics::class)->reset();

        return redirect()->route('webcontent.proposals.index')->with('success', 'Discovery topics reset to the .env / config default.');
    }

    public function approve(Request $request, ContentProposal $proposal)
    {
        return $this->decide($proposal, approve: true);
    }

    public function discard(Request $request, ContentProposal $proposal)
    {
        return $this->decide($proposal, approve: false);
    }

    protected function decide(ContentProposal $proposal, bool $approve)
    {
        if ($proposal->status !== ContentProposal::STATUS_PENDING) {
            return $this->respond($proposal, null, sprintf(
                'This proposal was already %s.', $proposal->status
            ));
        }

        try {
            if ($approve) {
                $proposal->apply();
                $message = sprintf('Applied: %s [%s].', strtoupper($proposal->action), $proposal->slug);
            } else {
                $proposal->reject();
                $message = sprintf('Discarded: %s [%s].', strtoupper($proposal->action), $proposal->slug);
            }
        } catch (\Throwable $e) {
            // Never hide failures from the test suite.
            if (app()->environment('testing')) {
                throw $e;
            }

            report($e);

            return $this->respond($proposal, null, 'Could not apply: '.$e->getMessage());
        }

        return $this->respond($proposal, $message, null);
    }

    protected function authorizeAdmin(): void
    {
        $ability = config('webcontent.gate');

        if ($ability) {
            Gate::authorize($ability, ContentProposal::class);
        }
    }

    /**
     * Signed-link clicks (from email/Telegram) get a small standalone
     * confirmation page; normal navigation is redirected back to the review
     * list when possible.
     */
    protected function respond(ContentProposal $proposal, ?string $success, ?string $error)
    {
        if (request()->wantsJson()) {
            return response()->json([
                'status' => $proposal->refresh()->status,
                'message' => $success ?? $error,
            ], $error ? 422 : 200);
        }

        // Only bounce back to the list when the click came from it (in-app).
        // Email/Telegram clicks (no referrer) get the standalone confirmation
        // page, since the visitor may not be logged in.
        $referrer = (string) request()->headers->get('referer');
        $fromReviewList = str_starts_with($referrer, route('webcontent.proposals.index'));

        if ($error === null && $fromReviewList) {
            return redirect()->route('webcontent.proposals.index')->with('success', $success);
        }

        return view('webcontent::proposals.decision', [
            'proposal' => $proposal,
            'message' => $success ?? $error,
            'ok' => $success !== null,
        ]);
    }
}
