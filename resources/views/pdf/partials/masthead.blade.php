@php
    $pdfShared = \App\Support\PdfDocument::sharedViewData($pdfOrientation ?? 'portrait', $pdfLocale ?? 'en');
    $pdfLogoDataUri = $pdfLogoDataUri ?? $pdfShared['pdfLogoDataUri'];
@endphp
<div class="pdf-masthead">
    <table class="pdf-masthead-top">
        <tr>
            <td style="vertical-align: top;">
                @if (! empty($pdfLogoDataUri))
                    <img src="{{ $pdfLogoDataUri }}" alt="DFET SAT" class="pdf-masthead-logo">
                @endif
                <div class="pdf-eyebrow">{{ $eyebrow }}</div>
                <div class="pdf-doc-title">{{ $title }}</div>
                @if (! empty($metaHtml))
                    <div class="pdf-doc-meta">{!! $metaHtml !!}</div>
                @endif
            </td>
            @if (! empty($badgeHtml))
                <td style="width: 30%; text-align: right; vertical-align: top; padding-left: 12pt;">
                    <div class="pdf-masthead-badge">{!! $badgeHtml !!}</div>
                </td>
            @endif
        </tr>
    </table>
    <table class="pdf-masthead-rule">
        <tr>
            <td class="pdf-masthead-rule-gold"></td>
            <td class="pdf-masthead-rule-navy"></td>
        </tr>
    </table>
</div>
