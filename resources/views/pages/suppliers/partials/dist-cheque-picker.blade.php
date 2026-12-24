{{-- Sélection du chèque dans « Paiement Global Fournisseur ».
     Placé à l'intérieur de #distributePaymentForm : pas de <form> imbriqué, pas d'attributs name/required. --}}
<div id="dist_check_section" class="border rounded p-3 bg-light mb-3" style="display:none;">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h6 class="mb-0"><i class="fas fa-money-check me-1"></i>Sélection du Chèque</h6>
        <button type="button" class="btn btn-sm btn-success" id="dist_new_check_btn">
            <i class="fas fa-plus me-1"></i>Nouveau chèque entreprise
        </button>
    </div>

    <div id="dist_check_selected_info" class="alert alert-success py-2 mb-2" style="display:none;">
        <i class="fas fa-check-circle me-1"></i>Chèque sélectionné: <strong id="dist_check_selected_label"></strong>
        <button type="button" class="btn btn-sm btn-outline-danger ms-2" id="dist_check_clear_btn">Changer</button>
    </div>

    <div id="dist_check_amount_warning" class="alert alert-warning py-2 mb-2" role="alert" style="display:none;">
        <i class="fas fa-exclamation-triangle me-1"></i><span></span>
    </div>

    <div id="dist_new_check_form" class="border rounded bg-white p-3 mb-2" style="display:none;">
        <h6 class="mb-3">Nouveau chèque entreprise</h6>
        <div class="alert alert-danger py-2" id="dist_new_check_error" style="display:none;"></div>
        <div class="row">
            <div class="col-md-6 mb-2">
                <label class="form-label">Numéro de Chèque *</label>
                <input type="text" class="form-control" id="dist_new_check_number">
            </div>
            <div class="col-md-6 mb-2">
                <label class="form-label">Banque *</label>
                <input type="text" class="form-control" id="dist_new_check_bank">
            </div>
            <div class="col-md-4 mb-2">
                <label class="form-label">Montant (DH) *</label>
                <input type="number" class="form-control" id="dist_new_check_amount" step="any">
            </div>
            <div class="col-md-4 mb-2">
                <label class="form-label">Date d'émission *</label>
                <input type="date" class="form-control" id="dist_new_check_issue_date">
            </div>
            <div class="col-md-4 mb-2">
                <label class="form-label">Date d'échéance *</label>
                <input type="date" class="form-control" id="dist_new_check_due_date">
            </div>
            <div class="col-md-6 mb-2">
                <label class="form-label">Image du Chèque *</label>
                <input type="file" class="form-control" id="dist_new_check_file" accept=".pdf,.jpg,.jpeg,.png">
            </div>
            <div class="col-md-6 mb-2">
                <label class="form-label">Bénéficiaire</label>
                <input type="text" class="form-control" id="dist_new_check_payee">
            </div>
        </div>
        <div class="d-flex justify-content-end gap-2 mt-1">
            <button type="button" class="btn btn-sm btn-secondary" id="dist_new_check_cancel">Annuler</button>
            <button type="button" class="btn btn-sm btn-success" id="dist_new_check_save">
                <i class="fas fa-save me-1"></i>Enregistrer le chèque
            </button>
        </div>
    </div>

    <div id="dist_check_picker">
        <div class="table-responsive">
            <table class="table table-sm table-bordered bg-white mb-0">
                <thead class="table-light">
                    <tr>
                        <th>N° Chèque</th>
                        <th>Banque</th>
                        <th>Montant</th>
                        <th>Disponible</th>
                        <th>Image</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="dist_checks_body"></tbody>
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

            var selectedAmount = 0;

            // Simple avertissement : le paiement reste enregistrable.
            function updateAmountWarning() {
                var $warning = $('#dist_check_amount_warning');
                var entered = parseFloat(($('#dist_amount').val() || '').replace(',', '.'));
                if (!$('#dist_check_id').val() || isNaN(entered) || Math.abs(entered - selectedAmount) < 0.005) {
                    $warning.hide();
                    return;
                }
                $warning.find('span').text('Attention : le montant saisi (' + money(entered) +
                    ') est différent du montant du chèque (' + money(selectedAmount) +
                    ').');
                $warning.show();
            }

            function selectCheck(id, number, available) {
                selectedAmount = parseFloat(available);
                $('#dist_check_id').val(id);
                $('#dist_check_selected_label').text(number + ' (' + money(available) + ')');
                $('#dist_check_selected_info').show();
                $('#dist_check_picker').hide();
                updateAmountWarning();
            }

            function messageRow(text, css) {
                return $('<tr>').append($('<td colspan="6" class="text-center">').addClass(css).text(text));
            }

            function checkRow(c) {
                var $image = $('<td>');
                if (c.image_url) {
                    $image.append($('<a target="_blank">Voir</a>').attr('href', c.image_url));
                }
                var $use = $('<button type="button" class="btn btn-sm btn-primary">Utiliser</button>')
                    .click(function() {
                        selectCheck(c.check_id, c.check_number, c.available_amount);
                    });

                return $('<tr>').append(
                    $('<td>').text(c.check_number || 'N/A'),
                    $('<td>').text(c.bank_name || 'N/A'),
                    $('<td>').text(money(c.amount)),
                    $('<td>').text(money(c.available_amount)),
                    $image,
                    $('<td>').append($use)
                );
            }

            window.loadDistributeChecks = function() {
                var $body = $('#dist_checks_body').empty().append(messageRow('Chargement...', 'text-muted'));
                $.get("{{ route('raw-material-purchases.available-checks') }}")
                    .done(function(res) {
                        $body.empty();
                        var checks = res.success ? res.data : [];
                        [
                            ['entreprise', 'Nos chèques (Entreprise)', 'table-success'],
                            ['client', 'Chèques clients', 'table-info']
                        ].forEach(function(group) {
                            var list = checks.filter(function(c) {
                                return c.check_type === group[0];
                            });
                            $body.append($('<tr>').addClass(group[2])
                                .append($('<th colspan="6">').text(group[1])));
                            if (!list.length) {
                                $body.append(messageRow('Aucun chèque disponible', 'text-muted'));
                            }
                            list.forEach(function(c) {
                                $body.append(checkRow(c));
                            });
                        });
                    })
                    .fail(function() {
                        $body.empty().append(messageRow('Erreur', 'text-danger'));
                    });
            };

            function closeNewForm() {
                $('#dist_new_check_form').hide();
                $('#dist_new_check_error').hide();
            }

            function openNewForm() {
                var today = new Date();
                var due = new Date();
                due.setDate(due.getDate() + 30);

                $('#dist_new_check_form input').val('');
                $('#dist_new_check_error').hide();
                $('#dist_new_check_amount').val(($('#dist_amount').val() || '').replace(',', '.'));
                $('#dist_new_check_issue_date').val(today.toISOString().split('T')[0]);
                $('#dist_new_check_due_date').val(due.toISOString().split('T')[0]);
                $('#dist_new_check_form').show();
                $('#dist_new_check_number').focus();
            }

            function showError(message) {
                $('#dist_new_check_error').text(message).show();
            }

            function saveNewCheck() {
                var file = $('#dist_new_check_file')[0].files[0];
                var fields = {
                    check_number: $('#dist_new_check_number').val().trim(),
                    bank_name: $('#dist_new_check_bank').val().trim(),
                    amount: $('#dist_new_check_amount').val(),
                    issue_date: $('#dist_new_check_issue_date').val(),
                    due_date: $('#dist_new_check_due_date').val()
                };
                if (Object.values(fields).some(function(v) { return !v; }) || !file) {
                    showError('Veuillez remplir tous les champs obligatoires, image comprise');
                    return;
                }

                var fd = new FormData();
                Object.keys(fields).forEach(function(key) {
                    fd.append(key, fields[key]);
                });
                fd.append('check_type', 'entreprise');
                fd.append('payee', $('#dist_new_check_payee').val());
                fd.append('check_file', file);
                fd.append('_token', '{{ csrf_token() }}');

                var $btn = $('#dist_new_check_save').prop('disabled', true);
                $('#dist_new_check_error').hide();

                $.ajax({
                    url: "{{ route('purchase-checks.store') }}",
                    type: 'POST',
                    data: fd,
                    processData: false,
                    contentType: false,
                    headers: {
                        Accept: 'application/json'
                    }
                }).done(function(res) {
                    if (!res.success) {
                        showError(res.message);
                        return;
                    }
                    closeNewForm();
                    loadDistributeChecks();
                    selectCheck(res.check_id, res.check_number, res.available_amount);
                }).fail(function(xhr) {
                    var errors = xhr.responseJSON?.errors;
                    showError(errors ? Object.values(errors)[0][0] :
                        (xhr.responseJSON?.message || 'Erreur lors de l\'ajout du chèque'));
                }).always(function() {
                    $btn.prop('disabled', false);
                });
            }

            $(function() {
                $('#dist_new_check_btn').click(openNewForm);
                $('#dist_new_check_cancel').click(closeNewForm);
                $('#dist_new_check_save').click(saveNewCheck);
                // Entrée enregistre le chèque, sans soumettre le paiement.
                $('#dist_new_check_form').on('keydown', 'input', function(e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        saveNewCheck();
                    }
                });
                $('#dist_check_clear_btn').click(function() {
                    $('#dist_check_id').val('');
                    $('#dist_check_selected_info').hide();
                    $('#dist_check_picker').show();
                    updateAmountWarning();
                });
                $('#dist_amount').on('input change', updateAmountWarning);
                // La page réinitialise le chèque et le montant avant d'ouvrir la fenêtre.
                $('#distributePaymentModal').on('shown.bs.modal', updateAmountWarning);
                $('#distributePaymentModal').on('hidden.bs.modal', closeNewForm);
            });
        })();
    </script>
@endpush
