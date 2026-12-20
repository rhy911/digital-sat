@once
    @push('styles')
        @vite(['resources/css/community.css'])
    @endpush
@endonce

@php
    $askModalHasErrors = $errors->storeThread->any();
    $askPrefillOpen = !empty($askPrefill['open']);
    $askInitialCategory = old('category', $activeCategory ?? '');
    $askInitialTitle = old('title', $askPrefill['title'] ?? '');
    $askInitialBody = old('body', $askPrefill['body'] ?? '');
@endphp

<x-ui.modal id="modal-ask-question" title="Ask a Question" maxWidth="xl">
    <div @if ($askModalHasErrors || $askPrefillOpen)
        x-init="$nextTick(() => {
            $dispatch('open-modal', 'modal-ask-question');
            @if ($askModalHasErrors)
                $nextTick(() => document.querySelector('#modal-ask-question [aria-invalid=true]')?.focus());
            @else
                $nextTick(() => document.querySelector('#ask-modal-body')?.focus());
            @endif
        })"
    @endif>
        <form method="POST" action="{{ route('forum.store') }}" class="community-form">
            @csrf

            <div class="community-field">
                <label for="ask-modal-title" class="community-label">Question title</label>
                <input id="ask-modal-title" type="text" name="title" maxlength="150" required autocomplete="off"
                    placeholder="e.g., How do I spot quadratic vertex traps without expanding?"
                    value="{{ $askInitialTitle }}"
                    class="community-input"
                    aria-describedby="ask-modal-title-hint{{ $errors->storeThread->has('title') ? ' ask-modal-title-error' : '' }}"
                    @if ($errors->storeThread->has('title')) aria-invalid="true" @endif>
                <p id="ask-modal-title-hint" class="community-hint">Keep it specific so instructors and peers can help quickly (max 150 characters).</p>
                @error('title', 'storeThread')
                    <p id="ask-modal-title-error" class="community-error">{{ $message }}</p>
                @enderror
            </div>

            <div class="community-field">
                <label for="ask-modal-category" class="community-label">Category</label>
                <select id="ask-modal-category" name="category" required class="community-select community-select--full"
                    @if ($errors->storeThread->has('category')) aria-invalid="true" aria-describedby="ask-modal-category-error" @endif>
                    @foreach ($categories as $category)
                        <option value="{{ $category }}" @selected($askInitialCategory === $category)>{{ $category }}</option>
                    @endforeach
                </select>
                @error('category', 'storeThread')
                    <p id="ask-modal-category-error" class="community-error">{{ $message }}</p>
                @enderror
            </div>

            <div class="community-field">
                <label for="ask-modal-body" class="community-label">Details</label>
                <textarea id="ask-modal-body" name="body" rows="6" maxlength="5000" required
                    placeholder="Share what you tried so far and where you got stuck."
                    class="community-textarea"
                    aria-describedby="ask-modal-body-hint{{ $errors->storeThread->has('body') ? ' ask-modal-body-error' : '' }}"
                    @if ($errors->storeThread->has('body')) aria-invalid="true" @endif>{{ $askInitialBody }}</textarea>
                <p id="ask-modal-body-hint" class="community-hint">Supports Markdown and math like <code>$x^2 + 6x + 9$</code>.</p>
                @error('body', 'storeThread')
                    <p id="ask-modal-body-error" class="community-error">{{ $message }}</p>
                @enderror
            </div>

            <div class="flex items-center justify-end gap-2.5 pt-2">
                <x-ui.button type="button" variant="secondary" @click="$dispatch('close-modal', 'modal-ask-question')">Cancel</x-ui.button>
                <x-ui.button type="submit" variant="primary">Post question</x-ui.button>
            </div>
        </form>
    </div>
</x-ui.modal>
