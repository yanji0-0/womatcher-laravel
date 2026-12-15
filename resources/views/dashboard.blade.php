@extends('layouts.matcher-app')

@section('title', 'Overview')
@section('meta-description', 'Choose a record matching workspace')

@section('content')
    <section class="platform-hero">
        <p class="eyebrow">Matching Tools</p>
        <h1>Choose a matching workspace</h1>
        <p>Use the purpose-built tool for the source records you need to compare.</p>
    </section>

    <section class="tool-grid" aria-label="Available matching tools">
        <article class="tool-card">
            <div class="tool-icon" aria-hidden="true">WO</div>
            <div>
                <p class="eyebrow">Available now</p>
                <h2>Work Order Matcher</h2>
                <p>Extract work-order records from PDF or XLSX sources, compare 7-digit Sequence numbers with 9-digit ELB work orders, review suggestions, and export confirmed pairs.</p>
            </div>
            <a class="btn btn-primary" href="{{ route('work-order-matcher.index') }}">Open Work Order Matcher</a>
        </article>

        <article class="tool-card">
            <div class="tool-icon tool-icon-acceptance" aria-hidden="true">AM</div>
            <div>
                <p class="eyebrow">Foundation ready</p>
                <h2>Acceptance Matcher</h2>
                <p>Prepare AIM and ETL flight records for a deterministic comparison workflow with separate-file and single-workbook intake options.</p>
            </div>
            <a class="btn btn-primary" href="{{ route('acceptance-matcher') }}">Open Acceptance Matcher</a>
        </article>
    </section>
@endsection
