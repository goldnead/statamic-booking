@foreach ($answers as $answer)
{!! \Goldnead\StatamicBooking\Support\MailText::markdown($answer['label']) !!}: {!! \Goldnead\StatamicBooking\Support\MailText::markdown(\Goldnead\StatamicBooking\Native\TypeSnapshot::answerText($answer['value'], $language ?? null)) !!}

@endforeach
