@push('scripts')
    <script src="{{ asset('assets/libs/tinymce/tinymce.min.js') }}"></script>
    {{-- Loaded up front so the editor does not fetch them one by one while starting --}}
    @foreach (['models/dom/model', 'themes/silver/theme', 'icons/default/icons', 'plugins/lists/plugin', 'plugins/table/plugin', 'plugins/link/plugin'] as $file)
        <script src="{{ asset('assets/libs/tinymce/' . $file . '.min.js') }}"></script>
    @endforeach
    <script>
        (function() {
            const textarea = document.getElementById('observation');

            // If the library is missing, the plain textarea stays usable.
            if (!textarea || !window.tinymce) return;

            // Visible box shown instead of a blank space while the editor starts.
            const loader = document.createElement('div');
            loader.className = 'd-flex align-items-center justify-content-center border rounded text-muted';
            loader.style.height = '320px';
            loader.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Chargement de l\'éditeur...';
            textarea.before(loader);
            textarea.classList.add('d-none');

            function showEditorArea() {
                loader.remove();
                textarea.classList.remove('d-none');
            }

            // Fall back to the plain textarea if the editor never starts.
            const fallback = setTimeout(function() {
                tinymce.remove('#observation');
                textarea.style.visibility = '';
                showEditorArea();
            }, 10000);

            tinymce.init({
                selector: '#observation',
                base_url: "{{ asset('assets/libs/tinymce') }}",
                suffix: '.min',
                height: 320,
                menubar: false,
                branding: false,
                promotion: false,
                placeholder: textarea.placeholder,
                plugins: 'lists table link',
                toolbar: 'undo redo | blocks fontsize | bold italic underline strikethrough | forecolor backcolor | ' +
                    'alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | table link | removeformat',
                font_size_formats: '8px 9px 10px 11px 12px 13px 14px 16px 18px 20px',
                // Keep the formatting of pasted content (Word, Excel, web pages).
                paste_data_images: false,
                paste_webkit_styles: 'all',
                paste_remove_styles_if_webkit: false,
                content_style: "body { font-family: 'DejaVu Sans', sans-serif; font-size: 13px; } p { margin: 0 0 4px; }",
                setup: function(editor) {
                    editor.on('init', function() {
                        clearTimeout(fallback);
                        showEditorArea();
                        // The textarea itself stays hidden behind the editor.
                        textarea.style.display = 'none';
                    });

                    // Keep the underlying textarea in sync for the AJAX form submit.
                    editor.on('change input undo redo', function() {
                        editor.save();
                    });
                }
            });
        })();
    </script>
@endpush
