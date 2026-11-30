@php
    $articlePath = \App\Support\BlogUrl::path($blog);
    $articleUrl  = 'armely.com' . $articlePath;
    $published   = $blog->date ? \Carbon\Carbon::parse($blog->date)->format('F j, Y') : null;
    $author      = trim((string) ($blog->author ?? '')) ?: 'Armely Team';
    $wordCount   = str_word_count(strip_tags($bodyHtml));
    $readMinutes = max(1, (int) round($wordCount / 220));

    $logoPath = public_path('images/logo/armely-logo-email.png');
    $hasLogo  = file_exists($logoPath);

    $featuredSrc = null;
    if (!empty($blog->image_path)) {
        $candidate = \App\Support\BlogMedia::filesystemPath($blog->image_path);
        if (str_starts_with($candidate, 'http://') || str_starts_with($candidate, 'https://') || file_exists($candidate)) {
            $featuredSrc = $candidate;
        }
    }
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>{{ $blog->title }} | Armely</title>
<style>
    /* Page box: content area sits inside these margins; header/footer live in the margins. */
    @page { margin: 26mm 20mm 22mm 20mm; }

    * { box-sizing: border-box; }

    body {
        margin: 0;
        font-family: 'DejaVu Sans', Arial, sans-serif;
        font-size: 9.6pt;
        line-height: 1.55;
        color: #1f2937;
    }

    /* ── Running header (every page) ── */
    #page-header {
        position: fixed;
        top: -18mm; left: 0; right: 0;
        height: 12mm;
        border-bottom: 1.2pt solid #1e3a6d;
    }
    #page-header table { width: 100%; border-collapse: collapse; }
    #page-header td { vertical-align: bottom; padding: 0 0 2.2mm 0; }
    #page-header .logo img { height: 7mm; width: auto; }
    #page-header .logo-text { font-size: 17pt; font-weight: 700; color: #2556a8; letter-spacing: -0.5px; }
    #page-header .label {
        text-align: right; font-size: 7pt; color: #5b6b85;
        letter-spacing: 1.4px; text-transform: uppercase;
    }
    #page-header .label b { color: #1e3a6d; }

    /* ── Running footer (every page) ── */
    #page-footer {
        position: fixed;
        bottom: -15mm; left: 0; right: 0;
        height: 9mm;
        border-top: 0.6pt solid #cfd9ea;
        font-size: 7pt; color: #7b8aa3;
    }
    #page-footer table { width: 100%; border-collapse: collapse; }
    #page-footer td { padding-top: 2.4mm; vertical-align: top; }
    #page-footer .brand { color: #1e3a6d; font-weight: 700; }
    #page-footer .title { text-align: center; color: #94a3b8; }
    #page-footer .pageno { text-align: right; white-space: nowrap; }

    /* ── Title block (first page) ── */
    .eyebrow {
        font-size: 7.5pt; font-weight: 700; color: #2f6fd0;
        letter-spacing: 1.8px; text-transform: uppercase;
        margin: 2mm 0 3mm;
    }
    .eyebrow .dot { color: #b8c6dc; }
    h1.title {
        font-size: 23pt; line-height: 1.18; font-weight: 700;
        color: #12294f; margin: 0 0 5mm; letter-spacing: -0.3px;
    }
    .meta { width: 100%; border-collapse: collapse; margin-bottom: 5mm; }
    .meta td {
        vertical-align: top; padding: 2.4mm 4mm 2.4mm 0;
        border-top: 0.6pt solid #dbe3f0; border-bottom: 0.6pt solid #dbe3f0;
    }
    .meta td + td { padding-left: 4mm; border-left: 0.6pt solid #dbe3f0; }
    .meta .k {
        display: block; font-size: 6.5pt; color: #8a97ad;
        text-transform: uppercase; letter-spacing: 1.2px; margin-bottom: 0.6mm;
    }
    .meta .v { font-size: 8.8pt; font-weight: 700; color: #1e3a6d; }

    .hero { margin: 0 0 6mm; }
    .hero img { width: 100%; height: auto; border-radius: 4px; }

    /* ── Article body ── */
    .body p { margin: 0 0 2.6mm; }
    .body > p:first-child { font-size: 11pt; line-height: 1.55; color: #334155; }

    .body h2 {
        font-size: 13.5pt; line-height: 1.3; font-weight: 700; color: #12294f;
        margin: 7mm 0 3mm; padding: 0 0 0 3mm;
        border-left: 1.4mm solid #2f6fd0;
        page-break-after: avoid; page-break-inside: avoid;
    }
    .body h3 {
        font-size: 11.5pt; font-weight: 700; color: #1e3a6d;
        margin: 6mm 0 2.4mm; page-break-after: avoid;
    }
    .body h4, .body h5, .body h6 {
        font-size: 10pt; font-weight: 700; color: #1e3a6d;
        margin: 4mm 0 2mm; page-break-after: avoid;
    }
    .body h2 strong, .body h3 strong, .body h4 strong { color: inherit; }

    .body ul, .body ol { margin: 0 0 3mm; padding-left: 6mm; }
    .body li { margin: 0 0 1.4mm; padding-left: 1mm; }
    .body li p { margin: 0; }

    .body strong, .body b { color: #12294f; }
    .body a { color: #2556a8; text-decoration: none; border-bottom: 0.5pt solid #9db7e3; }

    .body blockquote {
        margin: 3mm 0 4mm; padding: 3mm 4.5mm;
        background: #f3f7fd; border-left: 1mm solid #2f6fd0;
        color: #24406e; font-style: italic; font-size: 10pt;
        page-break-inside: avoid;
    }
    .body blockquote p { margin: 0; }

    .body table { width: 100%; border-collapse: collapse; margin: 3mm 0 4mm; font-size: 8.8pt; }
    .body th { background: #1e3a6d; color: #fff; padding: 2mm 3mm; text-align: left; }
    .body td { padding: 1.8mm 3mm; border-bottom: 0.6pt solid #dbe3f0; vertical-align: top; }

    .body img {
        max-width: 100%; height: auto; display: block;
        margin: 4mm auto; border-radius: 4px; page-break-inside: avoid;
    }

    .body pre, .body code {
        font-family: 'DejaVu Sans Mono', monospace; font-size: 8.4pt;
        background: #f1f5f9; border-radius: 3px; padding: 0.4mm 1.2mm;
    }
    .body pre { padding: 3mm 4mm; white-space: pre-wrap; border-left: 1mm solid #2f6fd0; }

    .body hr { border: 0; border-top: 0.6pt solid #dbe3f0; margin: 5mm 0; }

    /* ── Closing call-to-action ── */
    .closing {
        margin-top: 8mm; padding: 5mm 6mm;
        background: #12294f; color: #dbe6f7; border-radius: 4px;
        page-break-inside: avoid;
    }
    .closing .h { font-size: 11.5pt; font-weight: 700; color: #ffffff; margin-bottom: 1.5mm; }
    .closing .t { font-size: 8.8pt; line-height: 1.5; margin-bottom: 2.5mm; }
    .closing .links { font-size: 8.5pt; font-weight: 700; color: #8fc0ff; }
    .closing .links .sep { color: #4d6a99; padding: 0 2mm; }

    .source-note { margin-top: 4mm; font-size: 7pt; color: #94a3b8; text-align: center; }
</style>
</head>
<body>

<div id="page-header">
    <table><tr>
        <td class="logo">
            @if($hasLogo)
                <img src="{{ $logoPath }}" alt="Armely">
            @else
                <span class="logo-text">armely</span>
            @endif
        </td>
        <td class="label"><b>Insights</b> &nbsp;|&nbsp; Technology &amp; Business Solutions</td>
    </tr></table>
</div>

<div id="page-footer">
    <table><tr>
        <td style="width:34%"><span class="brand">armely.com</span> &nbsp;&middot;&nbsp; &copy; {{ date('Y') }} Armely</td>
        <td class="title" style="width:46%">{{ \Illuminate\Support\Str::limit($blog->title, 60) }}</td>
        <td class="pageno" style="width:20%"></td>
    </tr></table>
</div>

<div class="eyebrow">Armely Blog <span class="dot">&nbsp;&bull;&nbsp;</span> Article</div>
<h1 class="title">{{ $blog->title }}</h1>

<table class="meta"><tr>
    <td><span class="k">Written by</span><span class="v">{{ $author }}</span></td>
    @if($published)
        <td><span class="k">Published</span><span class="v">{{ $published }}</span></td>
    @endif
    <td><span class="k">Reading time</span><span class="v">{{ $readMinutes }} min read</span></td>
</tr></table>

@if($featuredSrc)
<div class="hero">
    <img src="{{ $featuredSrc }}" alt="{{ $blog->title }}">
</div>
@endif

<div class="body">
    {!! $bodyHtml !!}
</div>

<div class="closing">
    <div class="h">Talk to Armely</div>
    <div class="t">Want help putting these ideas into practice? Our team helps organisations turn technology into measurable business results.</div>
    <div class="links">armely.com/contact<span class="sep">|</span>armely.com/blog</div>
</div>

<div class="source-note">
    Read online at {{ $articleUrl }} &nbsp;&middot;&nbsp; Downloaded {{ now()->format('F j, Y') }}
</div>

</body>
</html>
