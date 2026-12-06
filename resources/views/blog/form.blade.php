<x-layouts.student :user="$user" :title="$isEdit ? 'Edit article' : 'Write an article'" header-type="none" ui="product">
    @push('styles')
        @vite(['resources/css/community.css'])
    @endpush

    @push('scripts')
        @vite(['resources/js/blog/editor.js'])
    @endpush

    @php
        $initialStatus = old('status', $isEdit && $post->isPublished() ? 'published' : 'draft');
        $cancelUrl = $isEdit ? route('blog.show', $post) : route('blog.index');
        $thumbnailId = old('thumbnail_media_id', $post->thumbnail?->ulid);
    @endphp

    <div class="app-shell app-shell--no-list">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user, 'blog')" />

        <main class="shell-content">
            <x-ui.flash />

            <div class="community-shell community-shell--reading">
                <nav aria-label="Breadcrumb">
                    <a href="{{ $cancelUrl }}" class="community-back-link">
                        <x-ui.icon name="arrow-left" class="w-4 h-4" />
                        {{ $isEdit ? 'Back to article' : 'All articles' }}
                    </a>
                </nav>

                <header class="community-header">
                    <div class="community-header__lead">
                        <h1 class="community-title">{{ $isEdit ? 'Edit article' : 'Write an article' }}</h1>
                        <p class="community-subtitle">Share clear, practical SAT strategies with students and fellow instructors.</p>
                    </div>
                </header>

                <div class="community-paper">
                    <form method="POST" action="{{ $isEdit ? route('blog.update', $post) : route('blog.store') }}" class="community-form"
                        data-blog-editor-form data-upload-url="{{ route('blog.media.store') }}" data-preview-url="{{ route('blog.preview') }}">
                        @csrf
                        @if ($isEdit)
                            @method('PUT')
                        @endif
                        <input type="hidden" name="body_format" value="html">
                        <input type="hidden" name="upload_token" value="{{ $uploadToken }}">
                        <input type="hidden" name="status" value="{{ $initialStatus }}">
                        <div class="community-error" data-editor-errors role="alert" tabindex="-1" hidden></div>
                        <p class="community-hint" data-editor-status role="status" aria-live="polite">Loading editor…</p>
                        <noscript><p class="community-error">Enable JavaScript to edit this article. Your saved article has not changed.</p></noscript>

                        <div class="community-field">
                            <label for="blog-title" class="community-label">Title</label>
                            <input id="blog-title" type="text" name="title" maxlength="191" required
                                value="{{ old('title', $post->title) }}"
                                placeholder="e.g., How to Use Desmos Sliders for Quadratic Constants"
                                class="community-input"
                                @if ($errors->has('title')) aria-invalid="true" aria-describedby="blog-title-error" @endif>
                            @error('title')
                                <p id="blog-title-error" class="community-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="community-field">
                            <label for="blog-category" class="community-label">Topic</label>
                            <select id="blog-category" name="category" required class="community-select community-select--full"
                                @if ($errors->has('category')) aria-invalid="true" aria-describedby="blog-category-error" @endif>
                                @foreach ($categories as $category)
                                    <option value="{{ $category }}" @selected(old('category', $post->category) === $category)>{{ $category }}</option>
                                @endforeach
                            </select>
                            @error('category')
                                <p id="blog-category-error" class="community-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="community-field">
                            <label for="blog-excerpt" class="community-label">Summary <span class="font-normal text-slate-600">(optional)</span></label>
                            <textarea id="blog-excerpt" name="excerpt" rows="2" maxlength="320"
                                placeholder="A one-sentence summary shown on the blog index."
                                class="community-textarea"
                                aria-describedby="blog-excerpt-hint{{ $errors->has('excerpt') ? ' blog-excerpt-error' : '' }}"
                                @if ($errors->has('excerpt')) aria-invalid="true" @endif>{{ old('excerpt', $post->excerpt) }}</textarea>
                            <p id="blog-excerpt-hint" class="community-hint">Up to 320 characters. Leave blank to auto-summarize the opening lines.</p>
                            @error('excerpt')
                                <p id="blog-excerpt-error" class="community-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="community-field">
                            <span id="blog-cover-label" class="community-label">Cover image <span class="font-normal text-slate-600">(optional)</span></span>
                            <input id="blog-thumbnail" type="file" accept="image/jpeg,image/png,image/webp" data-thumbnail-file aria-label="Cover image" hidden>
                            <input type="hidden" name="thumbnail_media_id" value="{{ $thumbnailId }}">
                            <div class="blog-cover-upload" data-thumbnail-drop role="group" aria-labelledby="blog-cover-label" aria-describedby="blog-cover-hint">
                                <div class="blog-thumbnail-preview" data-thumbnail-preview @if (!$thumbnailId) hidden @endif>
                                    <img @if ($thumbnailId) src="{{ route('blog.media.show', $thumbnailId) }}" @endif alt="Cover crop preview" data-thumbnail-image>
                                </div>
                                <div class="blog-cover-placeholder" data-thumbnail-empty @if ($thumbnailId) hidden @endif><x-ui.icon name="image" class="h-8 w-8" /></div>
                                <div class="blog-cover-details">
                                    <p class="blog-cover-title" data-thumbnail-title>{{ $thumbnailId ? 'Your cover image' : 'Add a cover image' }}</p>
                                    <p class="community-hint">Drop an image here, or choose a file.</p>
                                    <p id="blog-cover-hint" class="community-hint">JPEG, PNG, or WebP · Up to 5 MB.<br>Cards use a 16:9 crop. The article shows the full image.</p>
                                    <div class="blog-cover-actions">
                                        <x-ui.button type="button" variant="secondary" data-thumbnail-choose>{{ $thumbnailId ? 'Replace cover' : 'Choose cover' }}</x-ui.button>
                                        <x-ui.button type="button" variant="secondary" data-thumbnail-remove :hidden="!$thumbnailId">Remove cover</x-ui.button>
                                    </div>
                                </div>
                            </div>
                            <ul class="blog-upload-list" data-thumbnail-uploads aria-label="Cover image upload" hidden></ul>
                            <div class="blog-cover-description" data-thumbnail-description @if (!$thumbnailId) hidden @endif>
                                <label for="blog-thumbnail-alt" class="community-label">Cover description</label>
                                <input id="blog-thumbnail-alt" name="thumbnail_alt" maxlength="500" value="{{ old('thumbnail_alt', $post->thumbnail_alt) }}" class="community-input" placeholder="Describe the image for readers who cannot see it.">
                            </div>
                        </div>

                        <div class="community-field">
                            <label id="blog-content-label" class="community-label">Article content</label>
                            <div class="blog-editor-frame">
                                <div class="blog-editor-toolbar" role="toolbar" aria-label="Article formatting" aria-controls="blog-content-editor">
                                    <label for="blog-heading" class="sr-only">Text style</label>
                                    <select id="blog-heading" class="community-select" data-editor-heading>
                                        <option value="0">Paragraph</option><option value="2">Heading 2</option><option value="3">Heading 3</option>
                                    </select>
                                    @foreach (['bold' => ['Bold', 'type-bold'], 'italic' => ['Italic', 'type-italic'], 'underline' => ['Underline', 'type-underline'], 'alignLeft' => ['Align left', 'justify-left'], 'alignCenter' => ['Align center', 'justify-center'], 'alignRight' => ['Align right', 'justify-right'], 'bulletList' => ['Bullet list', 'list-ul'], 'orderedList' => ['Numbered list', 'list-ol'], 'link' => ['Link', 'link'], 'blockquote' => ['Quote', 'quote'], 'table' => ['Table', 'grid-3x3'], 'image' => ['Insert image', 'image'], 'formula' => ['Insert formula', 'sigma'], 'video' => ['Insert video', 'play'], 'undo' => ['Undo', 'undo'], 'redo' => ['Redo', 'redo']] as $command => [$label, $icon])
                                        @if ($command === 'undo')<span class="blog-editor-history" role="group" aria-label="History">@endif
                                        <x-ui.button type="button" variant="secondary" size="icon" class="blog-editor-tool aria-pressed:bg-[var(--ds-selection)] aria-pressed:border-[var(--ds-focus)]" data-editor-command="{{ $command }}" aria-label="{{ $label }}" title="{{ $label }}">
                                            <x-ui.icon :name="$icon" class="h-5 w-5" />
                                        </x-ui.button>
                                        @if ($command === 'redo')</span>@endif
                                    @endforeach
                                </div>
                                <div class="blog-table-tools" data-table-tools hidden aria-label="Table actions">
                                    @foreach (['addRowAfter' => ['Add row', 'row-add'], 'deleteRow' => ['Delete row', 'row-remove'], 'addColumnAfter' => ['Add column', 'column-add'], 'deleteColumn' => ['Delete column', 'column-remove'], 'deleteTable' => ['Delete table', 'trash']] as $command => [$label, $icon])
                                        <x-ui.button type="button" variant="secondary" size="icon" class="blog-editor-tool" data-table-command="{{ $command }}" aria-label="{{ $label }}" title="{{ $label }}">
                                            <x-ui.icon :name="$icon" class="h-5 w-5" />
                                        </x-ui.button>
                                    @endforeach
                                </div>
                                <div id="blog-content-editor" class="community-prose blog-prose blog-editor" data-blog-editor></div>
                            </div>
                            <textarea id="blog-body" name="body" hidden>{{ old('body', $post->editorHtml()) }}</textarea>
                            <input type="file" accept="image/jpeg,image/png,image/webp" multiple data-image-file hidden aria-label="Choose article images">
                            <p id="blog-body-hint" class="community-hint">Write visually, paste screenshots, or drop images into your article. Up to 30,000 characters.</p>
                            <ul class="blog-upload-list" data-upload-list aria-label="Image uploads" hidden></ul>
                            @error('body')<p class="community-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="flex items-center justify-end gap-3 flex-wrap pt-2 border-t border-slate-200">
                            <x-ui.button :href="$cancelUrl" variant="secondary">Cancel</x-ui.button>
                            <x-ui.button type="button" variant="secondary" data-editor-preview disabled>Preview</x-ui.button>
                            @if ($isEdit && $post->isPublished())
                                <x-ui.button type="button" variant="secondary" data-save-status="draft" data-move-draft disabled>Move to draft</x-ui.button>
                                <x-ui.button type="submit" variant="primary" data-save-status="published" disabled>Save changes</x-ui.button>
                            @else
                                <x-ui.button type="submit" variant="secondary" data-save-status="draft" disabled>Save draft</x-ui.button>
                                <x-ui.button type="submit" variant="primary" data-save-status="published" disabled>Publish</x-ui.button>
                            @endif
                        </div>
                    </form>
                </div>

                <dialog class="blog-dialog" data-formula-dialog aria-labelledby="formula-dialog-title">
                    <form method="dialog" class="community-form">
                        <h2 id="formula-dialog-title" class="community-section-heading">Insert formula</h2>
                        <label for="blog-latex" class="community-label">LaTeX formula</label>
                        <textarea id="blog-latex" class="community-textarea" rows="3" maxlength="10000" required></textarea>
                        <label for="blog-math-type" class="community-label">Placement</label>
                        <select id="blog-math-type" class="community-select"><option value="inline">Inline</option><option value="block">Separate line</option></select>
                        <div class="blog-formula-preview" data-formula-preview aria-live="polite"></div>
                        <div class="blog-dialog-actions"><x-ui.button type="button" variant="secondary" data-dialog-close>Cancel</x-ui.button><x-ui.button type="submit" variant="primary">Apply formula</x-ui.button></div>
                    </form>
                </dialog>
                <dialog class="blog-dialog" data-image-dialog aria-labelledby="image-dialog-title">
                    <form method="dialog" class="community-form">
                        <h2 id="image-dialog-title" class="community-section-heading">Edit image</h2>
                        <label for="blog-image-alt" class="community-label">Image description</label>
                        <input id="blog-image-alt" class="community-input" maxlength="500">
                        <p class="community-hint">Describe meaningful content for readers who cannot see the image. Leave empty for decorative images.</p>
                        <label for="blog-image-caption" class="community-label">Caption (optional)</label>
                        <input id="blog-image-caption" class="community-input" maxlength="2000">
                        <div class="blog-dialog-actions"><x-ui.button type="button" variant="secondary" data-dialog-close>Cancel</x-ui.button><x-ui.button type="button" variant="secondary" data-image-delete>Remove image</x-ui.button><x-ui.button type="submit" variant="primary">Apply image details</x-ui.button></div>
                    </form>
                </dialog>
                <dialog class="blog-dialog" data-url-dialog aria-labelledby="url-dialog-title">
                    <form method="dialog" class="community-form">
                        <h2 id="url-dialog-title" class="community-section-heading">Insert link</h2>
                        <label for="blog-url" class="community-label">URL</label>
                        <input id="blog-url" class="community-input" required>
                        <p class="community-error" data-url-error role="alert" hidden></p>
                        <div class="blog-dialog-actions"><x-ui.button type="button" variant="secondary" data-dialog-close>Cancel</x-ui.button><x-ui.button type="button" variant="secondary" data-link-remove>Remove link</x-ui.button><x-ui.button type="submit" variant="primary">Apply</x-ui.button></div>
                    </form>
                </dialog>
                <dialog class="blog-dialog blog-dialog--preview" data-preview-dialog aria-labelledby="preview-dialog-title">
                    <div class="blog-dialog-actions"><h2 id="preview-dialog-title" class="community-section-heading">Article preview</h2><x-ui.button type="button" variant="secondary" data-dialog-close>Close preview</x-ui.button></div>
                    <article><h3 class="community-title" data-preview-title></h3><div data-preview-cover></div><div class="community-prose blog-prose" data-preview-content></div></article>
                </dialog>
            </div>
        </main>
    </div>
</x-layouts.student>
