<x-mail::layout>
<x-slot:header>
<x-mail::header :url="config('app.url')">
DocuFlow
</x-mail::header>
</x-slot:header>

{{-- Inside HTML blocks, so nothing typed in a name or a remark is read as Markdown. --}}
<p>Hi {{ $name }},</p>

<p>{!! nl2br(e(preg_replace('/\R/u', "\n", $body))) !!}</p>

@if ($url)
<x-mail::button :url="$url">
Open in DocuFlow
</x-mail::button>
@endif

<x-slot:footer>
<x-mail::footer>
This is an automatic message from DocuFlow, DOST-STII.
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
