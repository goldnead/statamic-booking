<x-mail::message>
{{ __('statamic-booking::native.'.$bookingStatus.'_mail', ['title' => $title]) }}

{{ $appointmentText }} ({{ $timezone }})

@if ($cancelReason !== null)
{!! nl2br(\Goldnead\StatamicBooking\Support\MailText::markdown($cancelReason), false) !!}
@endif

@if ($bookingStatus === \Goldnead\StatamicBooking\Models\Booking::STATUS_REJECTED && ! $forHost)
[{{ __('statamic-booking::native.proposal_rebook') }}]({{ route('statamic-booking.native.embed', ['type' => $typeHandle, 'lang' => $language]) }})
@endif

@if ($refundDue)
{{ __('statamic-booking::native.refund_due') }}
@elseif (! empty($guestRefundDue))
{{ __('statamic-booking::native.refund_guest') }}
@endif

@if (isset($coachingCreditEffect))
{{ __('statamic-booking::native.'.$coachingCreditEffect) }}
@endif
</x-mail::message>
