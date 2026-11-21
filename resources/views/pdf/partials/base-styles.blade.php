@php
    $pdfShared = \App\Support\PdfDocument::sharedViewData($pdfOrientation ?? 'portrait', $pdfLocale ?? 'en');
    $pdfOrientation = $pdfOrientation ?? $pdfShared['pdfOrientation'];
    $pdfFonts = $pdfFonts ?? $pdfShared['pdfFonts'];
@endphp
@if (! empty($pdfFonts['regular']))
@font-face {
    font-family: 'Plus Jakarta Sans';
    font-style: normal;
    font-weight: 400;
    src: url('{{ $pdfFonts['regular'] }}') format('truetype');
}
@endif
@if (! empty($pdfFonts['italic']))
@font-face {
    font-family: 'Plus Jakarta Sans';
    font-style: italic;
    font-weight: 400;
    src: url('{{ $pdfFonts['italic'] }}') format('truetype');
}
@endif
@if (! empty($pdfFonts['medium']))
@font-face {
    font-family: 'Plus Jakarta Sans';
    font-style: normal;
    font-weight: 500;
    src: url('{{ $pdfFonts['medium'] }}') format('truetype');
}
@endif
@if (! empty($pdfFonts['semibold']))
@font-face {
    font-family: 'Plus Jakarta Sans';
    font-style: normal;
    font-weight: 600;
    src: url('{{ $pdfFonts['semibold'] }}') format('truetype');
}
@endif
@if (! empty($pdfFonts['bold']))
@font-face {
    font-family: 'Plus Jakarta Sans';
    font-style: normal;
    font-weight: 700;
    src: url('{{ $pdfFonts['bold'] }}') format('truetype');
}
@endif

@page {
    size: a4 {{ $pdfOrientation }};
    margin: 42pt 32pt 44pt 32pt;
}

@page :first {
    margin-top: 26pt;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 0;
    background: #ffffff;
    color: #10234a;
    font-family: 'Plus Jakarta Sans', 'DejaVu Sans', sans-serif;
    font-size: 9pt;
    line-height: 1.42;
}

h1, h2, h3, p {
    margin: 0;
    padding: 0;
}

.pdf-math-glyph {
    font-family: 'DejaVu Sans', sans-serif;
}

table.layout {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
}

table.layout > tbody > tr > td,
table.layout > tr > td {
    padding: 0;
    vertical-align: top;
}

/* Editorial Ink-Friendly Masthead */
.pdf-masthead {
    margin-bottom: 9pt;
}

.pdf-masthead-top {
    width: 100%;
    border-collapse: collapse;
    margin-bottom: 6pt;
}

.pdf-masthead-logo {
    height: 20pt;
    display: block;
    margin-bottom: 4.5pt;
}

.pdf-eyebrow {
    font-size: 7.5pt;
    font-weight: 700;
    letter-spacing: 0.9pt;
    text-transform: uppercase;
    color: #2f5bea;
    margin-bottom: 2pt;
}

.pdf-doc-title {
    font-size: 16pt;
    font-weight: 700;
    line-height: 1.16;
    letter-spacing: -0.2pt;
    color: #10234a;
}

.pdf-doc-meta {
    font-size: 8.2pt;
    color: #566175;
    margin-top: 3pt;
    line-height: 1.38;
}

.pdf-doc-meta strong {
    color: #10234a;
    font-weight: 600;
}

.pdf-masthead-badge {
    background: #f6f8fc;
    border: 0.75pt solid #cbd5e1;
    border-radius: 5pt;
    padding: 6pt 9pt;
    text-align: right;
    font-size: 8pt;
    color: #566175;
    line-height: 1.4;
}

.pdf-masthead-badge strong {
    color: #10234a;
}

.pdf-masthead-rule {
    width: 100%;
    border-collapse: collapse;
}

.pdf-masthead-rule-gold {
    width: 64pt;
    height: 2.5pt;
    background: #f6b93b;
    font-size: 1pt;
    line-height: 1pt;
}

.pdf-masthead-rule-navy {
    height: 2.5pt;
    background: #10234a;
    font-size: 1pt;
    line-height: 1pt;
}

/* Section Headers */
.pdf-section-title {
    font-size: 10pt;
    font-weight: 700;
    color: #10234a;
    border-left: 3pt solid #f6b93b;
    padding-left: 7pt;
    margin-top: 9.5pt;
    margin-bottom: 4pt;
    page-break-after: avoid;
}

.pdf-section-desc {
    font-size: 7.8pt;
    color: #566175;
    margin-top: -1.5pt;
    margin-bottom: 5pt;
    page-break-after: avoid;
}

.pdf-subsection-label {
    font-size: 7.5pt;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5pt;
    color: #566175;
    margin-bottom: 2.5pt;
}

/* Structural Cards & Bands */
.pdf-band {
    background: #f6f8fc;
    border: 0.75pt solid #cbd5e1;
    border-radius: 6pt;
    padding: 8pt 10pt;
    margin-bottom: 8pt;
    page-break-inside: avoid;
}

.pdf-card {
    background: #ffffff;
    border: 0.75pt solid #cbd5e1;
    border-radius: 5pt;
    padding: 7.5pt 9.5pt;
    margin-bottom: 7pt;
    page-break-inside: avoid;
}

.pdf-card-soft {
    background: #f6f8fc;
    border: 0.75pt solid #e2e8f0;
    border-radius: 5pt;
    padding: 6.5pt 8.5pt;
    page-break-inside: avoid;
}

.pdf-callout {
    background: #f6f8fc;
    border: 0.75pt solid #cbd5e1;
    border-left: 3pt solid #2f5bea;
    border-radius: 4pt;
    padding: 6.5pt 9.5pt;
    font-size: 8.3pt;
    color: #10234a;
    line-height: 1.42;
    margin-bottom: 8pt;
    page-break-inside: avoid;
}

/* KPI Strip (outer-flush via .pdf-kpi-gap spacers) */
.pdf-kpi-table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    margin-bottom: 8pt;
    table-layout: fixed;
    page-break-inside: avoid;
}

.pdf-kpi-cell {
    background: #f6f8fc;
    border: 0.75pt solid #cbd5e1;
    border-radius: 5pt;
    padding: 6pt 6pt;
    text-align: center;
    vertical-align: middle;
}

.pdf-kpi-gap {
    width: 1.5%;
    padding: 0;
    border: none;
    background: transparent;
}

.pdf-kpi-table--5 .pdf-kpi-cell {
    width: 18.8%;
}

.pdf-kpi-table--5 .pdf-kpi-gap {
    width: 1.5%;
}

.pdf-kpi-table--4 .pdf-kpi-cell {
    width: 23.8%;
}

.pdf-kpi-table--4 .pdf-kpi-gap {
    width: 1.6%;
}

.pdf-kpi-val {
    display: block;
    font-size: 14pt;
    font-weight: 700;
    line-height: 1.12;
    color: #10234a;
}

.pdf-kpi-lbl {
    display: block;
    font-size: 7.2pt;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.35pt;
    color: #566175;
    margin-top: 2.5pt;
}

.pdf-kpi-sub {
    display: block;
    font-size: 7.2pt;
    color: #566175;
    margin-top: 1.5pt;
}

/* Ink-Friendly Data Tables */
table.pdf-table {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
    margin-bottom: 8pt;
}

table.pdf-table thead {
    display: table-header-group;
}

table.pdf-table th {
    background: #f6f8fc;
    color: #10234a;
    font-size: 7.3pt;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.35pt;
    padding: 4.5pt 6.5pt;
    text-align: left;
    border-top: 0.75pt solid #cbd5e1;
    border-bottom: 1.25pt solid #10234a;
    vertical-align: middle;
}

table.pdf-table td {
    border-bottom: 0.6pt solid #e2e8f0;
    padding: 4.2pt 6.5pt;
    font-size: 8.3pt;
    color: #10234a;
    vertical-align: middle;
    word-wrap: break-word;
}

table.pdf-table tbody tr:nth-child(even) td {
    background: #fafbfd;
}

table.pdf-table tbody tr {
    page-break-inside: avoid;
}

table.pdf-table th.num,
table.pdf-table td.num,
.num {
    text-align: right;
}

table.pdf-table th.center,
table.pdf-table td.center,
.center {
    text-align: center;
}

/* WCAG AA Semantic Colors */
.text-navy { color: #10234a; }
.text-muted { color: #566175; }
.text-rw { color: #2f5bea; }
.text-math { color: #9a3412; }
.text-positive { color: #166534; }
.text-caution { color: #92400e; }
.text-alert { color: #991b1b; }

.small { font-size: 7.5pt; }
.bold { font-weight: 700; }
.semibold { font-weight: 600; }

/* Badges & Pills */
.badge {
    display: inline-block;
    font-size: 7pt;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.25pt;
    padding: 1.5pt 5pt;
    border-radius: 3pt;
    line-height: 1.25;
}

.badge-positive {
    background: #ecfdf5;
    color: #166534;
    border: 0.6pt solid #86efac;
}

.badge-caution {
    background: #fffbeb;
    color: #92400e;
    border: 0.6pt solid #fcd34d;
}

.badge-alert {
    background: #fef2f2;
    color: #991b1b;
    border: 0.6pt solid #fca5a5;
}

.badge-rw {
    background: #eff6ff;
    color: #1e40af;
    border: 0.6pt solid #bfdbfe;
}

.badge-math {
    background: #fff7ed;
    color: #9a3412;
    border: 0.6pt solid #fed7aa;
}

.badge-neutral {
    background: #f1f5f9;
    color: #334155;
    border: 0.6pt solid #cbd5e1;
}

/* Progress & Error Meters */
.meter-track {
    width: 100%;
    height: 4.5pt;
    background: #e2e8f0;
    border-radius: 2.5pt;
    overflow: hidden;
    margin-top: 2.5pt;
}

.meter-fill {
    height: 4.5pt;
    border-radius: 2.5pt;
}

.meter-rw { background: #2f5bea; }
.meter-math { background: #9a3412; }
.meter-positive { background: #166534; }
.meter-caution { background: #92400e; }
.meter-alert { background: #991b1b; }
