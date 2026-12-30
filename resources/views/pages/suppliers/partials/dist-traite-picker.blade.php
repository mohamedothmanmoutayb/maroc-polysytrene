{{-- Sélection de la traite dans « Paiement Global Fournisseur ».
     Placé à l'intérieur de #distributePaymentForm : pas de <form> imbriqué, pas d'attributs name/required. --}}
<div id="dist_traite_section" class="border rounded p-3 bg-light mb-3" style="display:none;">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h6 class="mb-0"><i class="fas fa-file-invoice me-1"></i>Sélection de la Traite</h6>
        <button type="button" class="btn btn-sm btn-warning" id="dist_new_traite_btn">
            <i class="fas fa-plus me-1"></i>Nouvelle traite
        </button>
    </div>

    <div id="dist_traite_selected_info" class="alert alert-success py-2 mb-2" style="display:none;">
        <i class="fas fa-check-circle me-1"></i>Traite sélectionnée: <strong id="dist_traite_selected_label"></strong>
        <button type="button" class="btn btn-sm btn-outline-danger ms-2" id="dist_traite_clear_btn">Changer</button>
    </div>

    <div id="dist_traite_amount_warning" class="alert alert-warning py-2 mb-2" role="alert" style="display:none;">
        <i class="fas fa-exclamation-triangle me-1"></i><span></span>
    </div>

    <div id="dist_new_traite_form" class="border rounded bg-white p-3 mb-2" style="display:none;">
        <h6 class="mb-3">Nouvelle traite</h6>
        <div class="alert alert-danger py-2" id="dist_new_traite_error" style="display:none;"></div>
        <div class="row">
            <div class="col-md-6 mb-2">
                <label class="form-label">Numéro de Traite</label>
                <input type="text" class="form-control" id="dist_new_traite_number" placeholder="Auto si vide">
            </div>
            <div class="col-md-6 mb-2">
                <label class="form-label">Banque</label>
                <input type="text" class="form-control" id="dist_new_traite_bank">
            </div>
            <div class="col-md-4 mb-2">
                <label class="form-label">Montant (DH) *</label>
                <input type="number" class="form-control" id="dist_new_traite_amount" step="any">
            </div>
            <div class="col-md-4 mb-2">
                <label class="form-label">Date d'émission *</label>
                <input type="date" class="form-control" id="dist_new_traite_issue_date">
            </div>
            <div class="col-md-4 mb-2">
                <label class="form-label">Date d'échéance *</label>
                <input type="date" class="form-control" id="dist_new_traite_due_date">
            </div>
            <div class="col-md-6 mb-2">
                <label class="form-label">Document (Traite scannée)</label>
                <input type="file" class="form-control" id="dist_new_traite_file" accept=".pdf,.jpg,.jpeg,.png">
            </div>
            <div class="col-md-6 mb-2">
                <label class="form-label">Tiré (Drawee)</label>
                <input type="text" class="form-control" id="dist_new_traite_drawee">
            </div>
        </div>
        <div class="d-flex justify-content-end gap-2 mt-1">
            <button type="button" class="btn btn-sm btn-secondary" id="dist_new_traite_cancel">Annuler</button>
            <button type="button" class="btn btn-sm btn-warning" id="dist_new_traite_save">
                <i class="fas fa-save me-1"></i>Enregistrer la traite
            </button>
        </div>
    </div>

    <div id="dist_traite_picker">
        <div class="table-responsive">
            <table class="table table-sm table-bordered bg-white mb-0">
                <thead class="table-light">
                    <tr>
                        <th>N° Traite</th>
                        <th>Banque</th>
                        <th>Montant</th>
                        <th>Échéance</th>
                        <th>Document</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="dist_traites_body"></tbody>
            </table>
        </div>
    </div>
</div>

@push('scripts')
    <script>
        (function() {
            function money(v) {
                return parseFloat(v).toFixed(2) + ' DH';
            }

            function formatDate(d) {
                if (!d) return '—';
                var date = new Date(d);
                return date.toLocaleDateString('fr-FR');
            }

            var selectedTraiteAmount = 0;

            // Simple avertissement : le paiement reste enregistrable.
            function updateTraiteAmountWarning() {
                var $warning = $('#dist_traite_amount_warning');
                var entered = parseFloat(($('#dist_amount').val() || '').replace(',', '.'));
                if (!$('#dist_traite_id').val() || isNaN(entered) || Math.abs(entered - selectedTraiteAmount) < 0.005) {
                    $warning.hide();
                    return;
                }
                $warning.find('span').text('Attention : le montant saisi (' + money(entered) +
                    ') est différent du montant de la traite (' + money(selectedTraiteAmount) +
                    ').');
                $warning.show();
            }

            function selectTraite(id, number, amount) {
                selectedTraiteAmount = parseFloat(amount);
                $('#dist_traite_id').val(id);
                $('#dist_traite_selected_label').text(number + ' (' + money(amount) + ')');
                $('#dist_traite_selected_info').show();
                $('#dist_traite_picker').hide();
                updateTraiteAmountWarning();
            }

            function messageRow(text, css) {
                return $('<tr>').append($('<td colspan="6" class="text-center">').addClass(css).text(text));
            }

            function traiteRow(t) {
                var $doc = $('<td>');
                if (t.document_url) {
                    $doc.append($('<a target="_blank">Voir</a>').attr('href', t.document_url));
                }
                var $use = $('<button type="button" class="btn btn-sm btn-warning">Utiliser</button>')
                    .click(function() {
                        selectTraite(t.traite_id, t.traite_number, t.amount);
                    });

                return $('<tr>').append(
                    $('<td>').text(t.traite_number || 'N/A'),
                    $('<td>').text(t.bank_name || 'N/A'),
                    $('<td>').text(money(t.amount)),
                    $('<td>').text(formatDate(t.due_date)),
                    $doc,
                    $('<td>').append($use)
                );
            }

            window.loadDistributeTraites = function() {
                var $body = $('#dist_traites_body').empty().append(messageRow('Chargement...', 'text-muted'));
                $.get("{{ route('raw-material-purchases.available-traites') }}")
                    .done(function(res) {
                        $body.empty();
                        var traites = res.success ? res.data : [];
                        if (!traites.length) {
                            $body.append(messageRow('Aucune traite disponible', 'text-muted'));
                            return;
                        }
                        traites.forEach(function(t) {
                            $body.append(traiteRow(t));
                        });
                    })
                    .fail(function() {
                        $body.empty().append(messageRow('Erreur', 'text-danger'));
                    });
            };

            function closeNewTraiteForm() {
                $('#dist_new_traite_form').hide();
                $('#dist_new_traite_error').hide();
            }

            function openNewTraiteForm() {
                var today = new Date();
                var due = new Date();
                due.setDate(due.getDate() + 30);

                $('#dist_new_traite_form input').val('');
                $('#dist_new_traite_error').hide();
                $('#dist_new_traite_amount').val(($('#dist_amount').val() || '').replace(',', '.'));
                $('#dist_new_traite_issue_date').val(today.toISOString().split('T')[0]);
                $('#dist_new_traite_due_date').val(due.toISOString().split('T')[0]);
                $('#dist_new_traite_form').show();
                $('#dist_new_traite_number').focus();
            }

            function showTraiteError(message) {
                $('#dist_new_traite_error').text(message).show();
            }

            function saveNewTraite() {
                var fields = {
                    traite_number: $('#dist_new_traite_number').val().trim(),
                    bank_name: $('#dist_new_traite_bank').val().trim(),
                    amount: $('#dist_new_traite_amount').val(),
                    issue_date: $('#dist_new_traite_issue_date').val(),
                    due_date: $('#dist_new_traite_due_date').val(),
                    drawee: $('#dist_new_traite_drawee').val().trim()
                };

                // Required fields (number is auto-generated if empty)
                if (!fields.amount || !fields.issue_date || !fields.due_date) {
                    showTraiteError('Veuillez remplir le montant et les dates');
                    return;
                }

                var fd = new FormData();
                Object.keys(fields).forEach(function(key) {
                    fd.append(key, fields[key]);
                });

                var file = $('#dist_new_traite_file')[0].files[0];
                if (file) {
                    fd.append('traite_document', file);
                }
                fd.append('_token', '{{ csrf_token() }}');

                var $btn = $('#dist_new_traite_save').prop('disabled', true);
                $('#dist_new_traite_error').hide();

                $.ajax({
                    url: "{{ route('purchase-traites.store') }}",
                    type: 'POST',
                    data: fd,
                    processData: false,
                    contentType: false,
                    headers: {
                        Accept: 'application/json'
                    }
                }).done(function(res) {
                    if (!res.success) {
                        showTraiteError(res.message);
                        return;
                    }
                    closeNewTraiteForm();
                    loadDistributeTraites();
                    selectTraite(res.traite_id, res.traite_number, res.amount);
                }).fail(function(xhr) {
                    var errors = xhr.responseJSON?.errors;
                    showTraiteError(errors ? Object.values(errors)[0][0] :
                        (xhr.responseJSON?.message || 'Erreur lors de l\'ajout de la traite'));
                }).always(function() {
                    $btn.prop('disabled', false);
                });
            }

            $(function() {
                $('#dist_new_traite_btn').click(openNewTraiteForm);
                $('#dist_new_traite_cancel').click(closeNewTraiteForm);
                $('#dist_new_traite_save').click(saveNewTraite);
                // Entrée enregistre la traite, sans soumettre le paiement.
                $('#dist_new_traite_form').on('keydown', 'input', function(e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        saveNewTraite();
                    }
                });
                $('#dist_traite_clear_btn').click(function() {
                    $('#dist_traite_id').val('');
                    $('#dist_traite_selected_info').hide();
                    $('#dist_traite_picker').show();
                    updateTraiteAmountWarning();
                });
                $('#dist_amount').on('input change', updateTraiteAmountWarning);
                $('#distributePaymentModal').on('shown.bs.modal', updateTraiteAmountWarning);
                $('#distributePaymentModal').on('hidden.bs.modal', closeNewTraiteForm);
            });
        })();
    </script>
@endpush
