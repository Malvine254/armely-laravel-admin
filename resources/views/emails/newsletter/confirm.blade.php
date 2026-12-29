@extends('emails.layouts.modern', ['emailTitle' => 'Confirm your subscription', 'emailBadge' => 'Armely Updates', 'emailAccent' => '#2f5597'])
@section('content')
<p style="margin:0 0 16px;font-size:16px">Confirm that you want to receive Armely newsletter updates.</p>
<p style="margin:0 0 16px">This link expires in {{ $expiryMinutes }} minutes. If you did not request this, you can ignore this message.</p>
@include('emails.partials.button', ['buttonUrl' => $confirmationUrl, 'buttonLabel' => 'Confirm subscription'])
@endsection
