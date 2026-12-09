<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\SingleLink;
use Goldnead\StatamicBooking\Support\Setup;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Statamic;
use Symfony\Component\HttpFoundation\Response;

class SingleLinksController extends CpController
{
    private const CREATED = 'statamic-booking.single_link_created';

    public function index(Request $request): InertiaResponse|Response
    {
        $this->authorize('manage booking setup');
        $title = __('statamic-booking::cp.single_links.title');
        if ($setup = Setup::guard($title, (new SingleLink)->getTable(), (new EventType)->getTable())) {
            return $setup;
        }

        $now = CarbonImmutable::now();
        $links = SingleLink::query()->with('eventType')->latest('id')->paginate(Statamic::cpPerPage($request->input('perPage')));
        $rows = $links->getCollection()->map(fn (SingleLink $link) => [
            'id' => $link->id,
            'eventType' => $link->eventType?->title,
            'note' => $link->note,
            'status' => $link->status($now),
            'expiresAt' => $link->expires_at?->toIso8601String(),
            'booking' => $link->booking_external_id,
            'url' => $this->url($link),
            'deleteUrl' => cp_route('booking.single-links.destroy', $link->id),
        ]);
        $createdId = $request->session()->get(self::CREATED);
        $createdLink = $createdId === null ? null : SingleLink::query()->find($createdId);

        Inertia::encryptHistory();

        $response = Inertia::render('statamic-booking::SingleLinks/Index', [
            'title' => $title,
            'rows' => $rows,
            'eventTypes' => EventType::query()->where('active', true)->orderBy('title')->get(['id', 'title', 'handle'])
                ->map(fn (EventType $type) => ['value' => $type->id, 'label' => $type->title.' ('.$type->handle.')']),
            'storeUrl' => cp_route('booking.single-links.store'),
            'createdUrl' => $createdLink === null ? null : $this->url($createdLink),
            'previousPage' => $links->previousPageUrl(),
            'nextPage' => $links->nextPageUrl(),
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('manage booking setup');
        $now = CarbonImmutable::now('UTC');
        $data = $request->validate([
            'event_type_id' => ['bail', 'required', 'integer', Rule::exists((new EventType)->getTable(), 'id')->where('active', true)],
            'note' => ['nullable', 'string', 'max:255'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:'.(int) $now->diffInDays(CarbonImmutable::parse('9999-12-31T23:59:59Z'))],
        ]);
        $link = SingleLink::issue(
            (int) $data['event_type_id'],
            $data['note'] ?? null,
            isset($data['expires_in_days']) ? $now->addDays((int) $data['expires_in_days']) : null,
        );

        return redirect(cp_route('booking.single-links.index'))->with(self::CREATED, $link->id);
    }

    public function destroy(int $link): RedirectResponse
    {
        $this->authorize('manage booking setup');
        $deleted = SingleLink::query()->findOrFail($link)->delete();

        return redirect(cp_route('booking.single-links.index'))->with(
            $deleted ? 'success' : 'error',
            __($deleted ? 'statamic-booking::cp.single_links.deleted' : 'statamic-booking::cp.single_links.delete_failed'),
        );
    }

    private function url(SingleLink $link): ?string
    {
        try {
            return route('statamic-booking.native.once', ['token' => $link->token]);
        } catch (DecryptException $e) {
            report($e);

            return null;
        }
    }
}
