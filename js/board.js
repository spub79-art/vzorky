// ==============================================================
// HLAVNÍ LOGIKA PRO NÁSTĚNKU (Filtry, Akce, Modály)
// ==============================================================

// 1. STAVOVÝ OBJEKT PRO FILTRY
var filters = {
    search: '',
    rejected: false,
    myTasks: false,
    urgent: false,
    showSysHistory: false
};

var SYS_HIST_KEY = 'vzorky_show_sys_history';

function applySysHistoryVisibility() {
    $('#board-container').toggleClass('board-hide-sys-history', !filters.showSysHistory);
    try { localStorage.setItem(SYS_HIST_KEY, filters.showSysHistory ? '1' : '0'); } catch (e) {}
    $('#btnToggleSysHistory')
        .toggleClass('btn-info', filters.showSysHistory)
        .toggleClass('btn-default', !filters.showSysHistory);
    refreshHistoryPreviews();
}

/** Náhled historie na kartě — bez zbytečného ořezu krátkých diskuzí. */
function refreshHistoryPreviews() {
    var contentCap = 76;
    var footerH = 20;

    $('#board-container .offer-comments-wrapper:not(.is-expanded), #board-container .offer-sys-msg-container:not(.is-expanded)').each(function() {
        var $wrap = $(this);
        $wrap.find('.history-expand-hint').remove();

        var hasVisible = false;
        $wrap.children('.history-row').each(function() {
            if ($(this).css('display') !== 'none') hasVisible = true;
        });

        $wrap.removeClass('history-preview-fit history-preview-overflow history-preview-empty');
        $wrap.css('max-height', '');

        if (!hasVisible) {
            $wrap.addClass('history-preview-empty').hide();
            return;
        }

        $wrap.show();
        var natural = this.scrollHeight;
        if (natural <= contentCap) {
            $wrap.addClass('history-preview-fit').removeAttr('title');
        } else {
            $wrap.addClass('history-preview-overflow')
                .css('max-height', (contentCap + footerH) + 'px')
                .append(
                    '<div class="history-expand-hint">' +
                    '<i class="glyphicon glyphicon-resize-full"></i> Celá diskuze' +
                    '</div>'
                );
        }
    });
}

var cur = { id: 0, st: 0, hasLab: false };

function openRequestDetail(reqId) {
    reqId = parseInt(reqId, 10);
    if (!reqId || !$('#mReqDetail').length) return;
    $('#mReqDetailContent').html(
        '<div style="padding:50px; text-align:center; color:#777;">' +
        '<i class="glyphicon glyphicon-refresh spinning" style="font-size: 30px;"></i><br><br>Načítám detail požadavku...' +
        '</div>'
    );
    $('#mReqDetail').modal('show');
    $.post('includes/ajax_request_detail.php', { id: reqId }, function(data) {
        $('#mReqDetailContent').html(data);
    }).fail(function() {
        $('#mReqDetailContent').html('<div class="alert alert-danger" style="margin:20px;">Chyba při načítání dat.</div>');
    });
}

function digestReturnUrl() {
    return window.location.search.indexOf('Souhrn') >= 0 ? 'index.php?Souhrn=1' : 'index.php?Pozadavek=1';
}

// 2. HLAVNÍ FUNKCE FILTROVÁNÍ
function applyFilters() {
    var term = filters.search.toLowerCase().trim();
    var cleanTerm = term.replace('#', '');

    $('.req-card').each(function() {
        var card = $(this);
        var isRejected = card.hasClass('offer-rejected');

        var id = card.data('req-id') ? card.data('req-id').toString() : '';
        var name = card.data('req-name') ? card.data('req-name').toString() : '';

        var matchesSearch = (term === '' || id.indexOf(cleanTerm) > -1 || name.indexOf(term) > -1);
        var matchesRejected = (!isRejected || filters.rejected);
        var matchesUrgent = (!filters.urgent || card.data('urgent') == 1);

        var matchesMyTasks = true;
        if (filters.myTasks) {
            var cardNeedsAction = card.hasClass('needs-my-action');
            var hasOfferNeedingAction = card.find('.offer-row.needs-my-action').length > 0;
            matchesMyTasks = (cardNeedsAction || hasOfferNeedingAction);
        }

        if (matchesSearch && matchesRejected && matchesMyTasks && matchesUrgent) {
            card.show();

            card.find('.offer-row').each(function() {
                var offerRow = $(this);
                var offerIsRejected = offerRow.hasClass('offer-rejected');

                if (filters.myTasks) {
                    offerRow.toggle(offerRow.hasClass('needs-my-action'));
                } else {
                    if ((offerIsRejected || offerRow.hasClass('offer-frozen')) && !filters.rejected) {
                        offerRow.hide();
                    } else {
                        offerRow.show();
                    }
                }
            });

        } else {
            card.hide();
        }
    });

    // Fronta kvality — stejné hledání / Urgent (KO/Led a K řešení na frontě nedávají smysl: jsou to jen aktivní položky)
    applyKvalitaFrontaFilters(term, cleanTerm);

    $('#btnToggleRejected')
        .html(filters.rejected ? '<i class="glyphicon glyphicon-eye-close"></i> Skrýt' : '<i class="glyphicon glyphicon-eye-open"></i> KO / Led')
        .toggleClass('btn-danger', filters.rejected)
        .toggleClass('btn-default', !filters.rejected);

    $('#btnToggleMyTasks')
        .html(filters.myTasks ? '<i class="glyphicon glyphicon-filter"></i> Vše' : '<i class="glyphicon glyphicon-filter"></i> K řešení')
        .toggleClass('btn-primary', filters.myTasks)
        .toggleClass('btn-default', !filters.myTasks);

    $('#btnToggleUrgent')
        .html(filters.urgent ? '<i class="glyphicon glyphicon-flash text-white"></i> ×Urgent' : '<i class="glyphicon glyphicon-flash text-danger"></i> Urgent')
        .toggleClass('btn-danger', filters.urgent)
        .toggleClass('btn-default', !filters.urgent);

    refreshHistoryPreviews();
}

/** Filtrování checklistové Fronty kvality (hledání + urgent).
 *  Číslo / #123 = jen ID požadavku (ne nabídky). Text = surovina / dodavatel. */
function applyKvalitaFrontaFilters(term, cleanTerm) {
    var $fronta = $('#kvalita-fronta');
    if (!$fronta.length) return;

    term = (term !== undefined && term !== null) ? term : filters.search.toLowerCase().trim();
    cleanTerm = (cleanTerm !== undefined && cleanTerm !== null) ? cleanTerm : term.replace(/#/g, '');
    var isNumeric = /^\d+$/.test(cleanTerm);

    // attr() — jQuery .data() u data-req-name spolehlivě nefunguje (camelCase)
    function kfAttr($el, name) {
        var v = $el.attr(name);
        return v != null ? String(v).toLowerCase() : '';
    }

    $fronta.find('.kf-row').each(function() {
        var $row = $(this);
        var id = kfAttr($row, 'data-req-id');
        var name = kfAttr($row, 'data-req-name');
        var dod = kfAttr($row, 'data-dod');
        var urgent = kfAttr($row, 'data-urgent') === '1' || $row.hasClass('is-urgent');

        var matchesSearch = true;
        if (term !== '') {
            if (isNumeric) {
                // Jen ID požadavku — ne nabídky (#30 v titulku by jinak falešně sedělo)
                matchesSearch = id.indexOf(cleanTerm) > -1;
            } else {
                matchesSearch = (name && name.indexOf(term) > -1)
                    || (dod && dod.indexOf(term) > -1);
            }
        }
        var matchesUrgent = (!filters.urgent || urgent);
        var show = matchesSearch && matchesUrgent;

        var $col = $row.closest('.kf-offer-col');
        if ($col.length) {
            $col.toggle(!!show);
        } else {
            $row.toggle(!!show);
        }
    });

    $fronta.find('.kf-group').each(function() {
        var $g = $(this);
        var visibleCols = $g.find('.kf-offer-col').filter(function() {
            return $(this).css('display') !== 'none';
        }).length;
        // Skupina sedí i podle názvu suroviny / ID požadavku
        if (visibleCols === 0 && term !== '') {
            var gName = kfAttr($g, 'data-req-name');
            var gId = kfAttr($g, 'data-req-id');
            var gMatch = isNumeric
                ? (cleanTerm !== '' && gId.indexOf(cleanTerm) > -1)
                : (gName && gName.indexOf(term) > -1);
            if (gMatch) {
                $g.find('.kf-offer-col').show();
                visibleCols = $g.find('.kf-offer-col').length;
            }
        }
        $g.toggle(visibleCols > 0);
    });
}

function reloadRequestDetailIfOpen(callback) {
    if (!$('#mReqDetail').hasClass('in')) {
        if (typeof callback === 'function') callback();
        return;
    }
    var detailId = $('#currentReqDetailId').val();
    if (!detailId) {
        if (typeof callback === 'function') callback();
        return;
    }
    $.post('includes/ajax_request_detail.php', { id: detailId }, function(html) {
        $('#mReqDetailContent').html(html);
        if (typeof callback === 'function') callback();
    });
}

function reloadBoard() {
    if (!$('#board-container').length) return;
    var url = window.location.href;
    var pending = 1;
    var after = function() {
        pending--;
        if (pending > 0) return;
        applyFilters();
        applySysHistoryVisibility();
        if (typeof $.fn.select2 !== 'undefined') { $('.select2-dod').select2({ dropdownParent: $('#mNN'), tags: true }); }
        initBoardReqSelect2();
        if (typeof window.refreshKvalitaFrontaUI === 'function') {
            window.refreshKvalitaFrontaUI();
        }
    };
    if ($('#kvalita-shell').length) {
        pending++;
        $('#kvalita-shell').load(url + ' #kvalita-shell > *', after);
    }
    $('#board-container').load(url + ' #board-container > *', after);
}

function safeReload(opts) {
    opts = opts || {};
    if (opts.closeDetail && $('#mReqDetail').hasClass('in')) {
        $('#mReqDetail').modal('hide');
    } else if ($('#mReqDetail').hasClass('in')) {
        reloadRequestDetailIfOpen();
    }
    // Blokovat reload boardu jen při „pracovních“ modalech (ne detail požadavku).
    var blocking = $('.modal.in').filter(function() {
        return this.id !== 'mReqDetail';
    }).length;
    if (blocking > 0 && !opts.forceBoard) return;
    reloadBoard();
}

var pendingNewRequest = null;

function initBoardReqSelect2() {
    if (typeof $.fn.select2 === 'undefined') return;

    var $sur = $('#mAddReqSurovina');
    if ($sur.length && !$sur.hasClass('select2-hidden-accessible')) {
        $sur.select2({
            dropdownParent: $('#mAddReq'),
            tags: true,
            placeholder: 'Vyberte nebo napište novou surovinu...',
            allowClear: true,
            createTag: function(params) {
                return { id: params.term, text: params.term, newTag: true };
            }
        });
    }

    $('.select2-req-zak').each(function() {
        var $el = $(this);
        if ($el.hasClass('select2-hidden-accessible')) return;
        $el.select2({
            dropdownParent: $el.closest('.modal'),
            tags: true,
            placeholder: 'Zákazníci (nepovinné)...',
            allowClear: true
        });
    });

    $('.select2-req-prod').each(function() {
        var $el = $(this);
        if ($el.hasClass('select2-hidden-accessible')) return;
        $el.select2({
            dropdownParent: $el.closest('.modal'),
            placeholder: 'Produkty (nepovinné)...',
            allowClear: true
        });
    });
}

function collectAddRequestPayload() {
    return {
        id_surovina: $('#mAddReqSurovina').val(),
        bio: $('#mAddReqBio').is(':checked') ? 1 : 0,
        vegan: $('#mAddReqVegan').is(':checked') ? 1 : 0,
        bezlepek: $('#mAddReqBezlepek').is(':checked') ? 1 : 0,
        kosher: $('#mAddReqKosher').is(':checked') ? 1 : 0,
        halal: $('#mAddReqHalal').is(':checked') ? 1 : 0,
        priorita: $('#mAddReqPrio').val(),
        mnozstvi: $('#mAddReqMnozstvi').val(),
        mj: $('#mAddReqMj').val(),
        poznamka: $('#mAddReqNote').val(),
        zakaznici: $('#mAddReqZakaznici').val() || [],
        produkty: $('#mAddReqProdukty').length ? ($('#mAddReqProdukty').val() || []) : [],
        krabice: $('#mAddReqKrabice').length && $('#mAddReqKrabice').is(':checked') ? 1 : 0,
        krabice_poznamka: $('#mAddReqKrabiceNote').length ? ($('#mAddReqKrabiceNote').val() || '') : '',
        za_terezu: $('#mAddReqZaTerezu').length && $('#mAddReqZaTerezu').is(':checked') ? 1 : 0
    };
}

function resetAddRequestForm() {
    $('#mAddReqSurovina').val(null).trigger('change');
    $('#mAddReqBio, #mAddReqVegan, #mAddReqBezlepek, #mAddReqKosher, #mAddReqHalal').prop('checked', false);
    $('#mAddReqPrio').val('0');
    $('#mAddReqMnozstvi').val('');
    $('#mAddReqMj').val('kg');
    $('#mAddReqNote').val('');
    if ($('#mAddReqZakaznici').length) $('#mAddReqZakaznici').val(null).trigger('change');
    if ($('#mAddReqProdukty').length) $('#mAddReqProdukty').val(null).trigger('change');
    if ($('#mAddReqKrabice').length) {
        $('#mAddReqKrabice').prop('checked', false);
        $('#mAddReqKrabiceNote').val('').hide();
    }
    // Kamila: výchozí znovu „za Terezu“
    if ($('#mAddReqZaTerezu').length) {
        $('#mAddReqZaTerezu').prop('checked', true);
    }
}

function resetAddRequestSaveBtn(btn) {
    if (btn && btn.length) {
        btn.prop('disabled', false).text('ZALOŽIT POŽADAVEK');
    }
}

function handleAddRequestResponse(r, btn, successModal) {
    var msg = (typeof r === 'string') ? r.trim() : '';
    if (msg === 'OK') {
        pendingNewRequest = null;
        // Po úspěchu vždy odblokovat tlačítko — safeReload dřív přeskočil reload,
        // dokud modal ještě měl class .in (animace hide), a druhé založení šlo jen po F5.
        resetAddRequestSaveBtn(btn);
        var $modal = $(successModal);
        var doReload = function() { safeReload({ forceBoard: true }); };
        if ($modal.hasClass('in') || $modal.hasClass('show')) {
            $modal.one('hidden.bs.modal', doReload).modal('hide');
        } else {
            doReload();
        }
        return;
    }
    if (msg.indexOf('EXACT_DUP|') === 0) {
        var existId = msg.split('|')[1];
        pendingNewRequest = collectAddRequestPayload();
        $('#dupExistId').text(existId);
        $('#mDuplicateWarning').data('exist-id', existId);
        resetAddRequestSaveBtn(btn);
        $(successModal).modal('hide');
        $('#mDuplicateWarning').modal('show');
        return;
    }
    if (typeof sysAlert === 'function') sysAlert(msg, 'danger'); else alert(msg);
    resetAddRequestSaveBtn(btn);
}

function submitAddRequest(extraData, btn) {
    var payload = collectAddRequestPayload();
    if (extraData) {
        $.extend(payload, extraData);
    }
    if (!payload.id_surovina) {
        sysAlert('Musíte vybrat surovinu!', 'warning');
        return;
    }
    if (btn) {
        btn.prop('disabled', true).text('Zakládám...');
    }
    $.post('includes/ajax_add_request.php', payload, function(r) {
        handleAddRequestResponse(r, btn, '#mAddReq');
    }).fail(function() {
        if (typeof sysAlert === 'function') sysAlert('Chyba spojení při zakládání požadavku.', 'danger');
        resetAddRequestSaveBtn(btn);
    });
}

// ==============================================================
// 3. DELEGOVANÉ UDÁLOSTI A EVENT LISTENERY
// ==============================================================
$(document).ready(function() {

    $(document).on('change', '#mAddReqKrabice', function() {
        if ($(this).is(':checked')) {
            $('#mAddReqKrabiceNote').show().focus();
        } else {
            $('#mAddReqKrabiceNote').hide().val('');
        }
    });

    // --- Filtry v horní liště ---
    $(document).on('click', '#btnToggleMyTasks', function(e) { e.preventDefault(); filters.myTasks = !filters.myTasks; applyFilters(); });
    $(document).on('click', '#btnToggleRejected', function(e) { e.preventDefault(); filters.rejected = !filters.rejected; applyFilters(); });
    $(document).on('click', '#btnToggleUrgent', function(e) { e.preventDefault(); filters.urgent = !filters.urgent; applyFilters(); });
    $(document).on('click', '#btnToggleSysHistory', function(e) {
        e.preventDefault();
        filters.showSysHistory = !filters.showSysHistory;
        applySysHistoryVisibility();
    });
    $(document).on('input', '#searchInput', function() { filters.search = $(this).val(); applyFilters(); });

    try {
        filters.showSysHistory = localStorage.getItem(SYS_HIST_KEY) === '1';
    } catch (e) {}
    applySysHistoryVisibility();
    $(window).on('load', refreshHistoryPreviews);

    // --- Inicializace Select2 ---
    if (typeof $.fn.select2 !== 'undefined') {
        $('.select2-dod').select2({ dropdownParent: $('#mNN'), tags: true, placeholder: "Napište nebo vyberte...", allowClear: true });
    }
    initBoardReqSelect2();

    $(document).on('click', '.btn-new-req', function(e) {
        e.preventDefault();
        if (!$('#mAddReq').length) {
            if (typeof sysAlert === 'function') sysAlert('Modal není k dispozici na této stránce.', 'warning');
            return;
        }
        resetAddRequestForm();
        $('#mAddReq').modal('show');
        initBoardReqSelect2();
    });

    // --- Export ---
    $(document).on('click', '#btnOpenExportModal', function() {
        $('#mExportModal').modal('show');
        $('#mExportModalBody').html('<div class="text-center text-muted" style="padding: 40px;"><i class="glyphicon glyphicon-refresh spinning" style="font-size: 30px;"></i><br><br>Sestavuji seznam...</div>');
        $.ajax({
            url: 'includes/ajax_export_wanted.php', type: 'GET',
            success: function(data) { $('#mExportModalBody').html(data); },
            error: function() { $('#mExportModalBody').html('<div class="alert alert-danger">Chyba spojení.</div>'); }
        });
    });

    $(document).on('click', '#btnCopyExport', function() {
        var textToCopy = $('#exportTextarea').val();
        if (!textToCopy) return;
        navigator.clipboard.writeText(textToCopy).then(function() {
            var btn = $('#btnCopyExport'); var originalText = btn.html();
            btn.removeClass('btn-success').addClass('btn-info').html('<i class="glyphicon glyphicon-ok"></i> Zkopírováno!');
            setTimeout(function() { btn.removeClass('btn-info').addClass('btn-success').html(originalText); }, 2000);
        });
    });

    // --- Komentáře a Urgence ---
    $(document).on('click', '.btn-urge-task', function(e) {
        e.preventDefault(); e.stopImmediatePropagation();
        $('#mUrgeReqId').val($(this).data('id'));
        $('#mUrgeSurRaw').val($(this).data('sur'));
        $('#mUrgeTaskModal').modal('show');
    });

    $('#btnConfirmUrge').on('click', function() {
        var reqId = $('#mUrgeReqId').val(), sur = $('#mUrgeSurRaw').val();
        var modalBtn = $(this), originalBtn = $('.btn-urge-task[data-id="'+reqId+'"]');
        modalBtn.prop('disabled', true).text('Odesílám...');
        originalBtn.removeClass('glyphicon-flash text-warning').addClass('glyphicon-refresh spinning text-muted');

        $.post('includes/ajax_urge_task.php', { id: reqId, surovina: sur }, function(r) {
            modalBtn.prop('disabled', false).text('Ano, urgovat');
            if (r.trim() === "OK") {
                $('#mUrgeTaskModal').modal('hide');
                originalBtn.removeClass('glyphicon-refresh spinning text-muted').addClass('glyphicon-ok text-success');
                setTimeout(function() { safeReload(); }, 2000);
            } else {
                if (typeof sysAlert === "function") sysAlert(r, "danger"); else alert(r);
                originalBtn.removeClass('glyphicon-refresh spinning text-muted').addClass('glyphicon-flash text-warning');
            }
        });
    });

    $(document).on('click', '.btn-digest-snooze', function(e) {
        e.preventDefault(); e.stopImmediatePropagation();
        var b = $(this);
        $('#mDigestSnoozeId').val(b.data('id'));
        $('#mDigestSnoozeNote').val(b.data('snooze-note') || '');
        $('#mDigestSnoozeDays').val('7');
        $('#mDigestSnooze').modal('show');
    });

    $('#mDigestSnoozeSave').on('click', function() {
        var btn = $(this);
        btn.prop('disabled', true).text('Ukládám…');
        $.post('includes/ajax_digest_snooze.php', {
            id: $('#mDigestSnoozeId').val(),
            days: $('#mDigestSnoozeDays').val(),
            poznamka: $('#mDigestSnoozeNote').val(),
            action: 'set'
        }, function(r) {
            btn.prop('disabled', false).text('Uložit');
            if ((r || '').trim() === 'OK') {
                $('#mDigestSnooze').modal('hide');
                safeReload();
            } else {
                if (typeof sysAlert === 'function') sysAlert(r, 'danger'); else alert(r);
            }
        });
    });

    $('#mDigestSnoozeClear').on('click', function() {
        var btn = $('#mDigestSnoozeSave');
        btn.prop('disabled', true);
        $.post('includes/ajax_digest_snooze.php', {
            id: $('#mDigestSnoozeId').val(),
            action: 'clear'
        }, function(r) {
            btn.prop('disabled', false);
            if ((r || '').trim() === 'OK') {
                $('#mDigestSnooze').modal('hide');
                safeReload();
            } else {
                if (typeof sysAlert === 'function') sysAlert(r, 'danger'); else alert(r);
            }
        });
    });

    // --- Stavy a priority požadavků ---
    $(document).on('click', '.btn-toggle-priority', function(e) {
        e.preventDefault(); e.stopImmediatePropagation();
        var icon = $(this), reqId = icon.data('id'), newPrio = (icon.data('prio') == 1) ? 0 : 1;
        icon.removeClass('glyphicon-exclamation-sign glyphicon-unchecked text-danger text-muted').addClass('glyphicon-refresh spinning');
        $.post('includes/ajax_update_priority.php', { id: reqId, priorita: newPrio }, function(r) {
            if (r.trim() === "OK") safeReload(); else { if (typeof sysAlert === "function") sysAlert("Chyba: " + r, "danger"); safeReload(); }
        });
    });

    $(document).on('click', '.btn-postpone-req', function(e) {
        e.stopPropagation(); var reqId = $(this).data('id');
        sysPrompt("Opravdu chcete tento požadavek ODLOŽIT k ledu?", function(reason) {
            $.post('includes/ajax_set_req_status.php', { id: reqId, status: 8, poznamka: reason }, function(r) {
                if(r.trim() === "OK") safeReload(); else sysAlert(r, "danger");
            });
        }, "Ano, odložit", "btn-warning");
    });

    $(document).on('click', '.btn-revive-req', function(e) {
        e.stopPropagation(); var reqId = $(this).data('id');
        sysPrompt("OŽIVENÍ POŽADAVKU<br>Napište kolegům krátký důvod:", function(reason) {
            $.post('includes/ajax_set_req_status.php', { id: reqId, status: 1, poznamka: reason }, function(r) {
                if(r.trim() === "OK") { filters.rejected = false; safeReload(); } else sysAlert(r, "danger");
            });
        }, "Ano, oživit", "btn-success");
    });

    $(document).on('click', '.btn-postpone-offer', function(e) {
        e.preventDefault(); e.stopPropagation();
        var offerId = $(this).data('id');
        sysPrompt("Odložit tuto nabídku K LEDU?<br><small class=\"text-muted\">Zmizí z fronty (není to KO).</small>", function(reason) {
            $.post('includes/ajax_postpone_offer.php', { id: offerId, action: 'set', poznamka: reason }, function(r) {
                r = (r || '').trim();
                if (r === 'OK') safeReload();
                else sysAlert(r || 'Chyba', 'danger');
            });
        }, "Odložit", "btn-warning");
    });

    $(document).on('click', '.btn-winning-offer', function(e) {
        e.preventDefault(); e.stopPropagation();
        var btn = $(this), offerId = btn.data('id'), cnt = btn.data('count') || '?';
        sysPrompt("Vítězná nabídka — poslat ostatní k ledu?<br><small class=\"text-muted\">" + cnt + " alternativ bude schováno (lze odledovat).</small>", function(reason) {
            btn.prop('disabled', true);
            $.post('includes/ajax_postpone_offer.php', { id: offerId, action: 'win', poznamka: reason }, function(r) {
                r = (r || '').trim();
                if (r.indexOf('OK') === 0) safeReload();
                else sysAlert(r || 'Chyba', 'danger');
                btn.prop('disabled', false);
            });
        }, "Ano, ostatní k ledu", "btn-success");
    });

    $(document).on('click', '.btn-revive-offer', function(e) {
        e.preventDefault(); e.stopPropagation();
        var offerId = $(this).data('id');
        sysPrompt("Odledovat tuto nabídku?<br><small class=\"text-muted\">Vrátí se do původního stavu ve workflow.</small>", function(reason) {
            $.post('includes/ajax_postpone_offer.php', { id: offerId, action: 'revive', poznamka: reason }, function(r) {
                r = (r || '').trim();
                if (r === 'OK') { filters.rejected = false; safeReload(); }
                else sysAlert(r || 'Chyba', 'danger');
            });
        }, "Odledovat", "btn-success");
    });

    $(document).on('click', '.btn-revive-all-offers', function(e) {
        e.preventDefault(); e.stopPropagation();
        var reqId = $(this).data('req-id');
        sysPrompt("Odledovat všechny nabídky k ledu u tohoto požadavku?", function(reason) {
            $.post('includes/ajax_postpone_offer.php', { id: 0, req_id: reqId, action: 'revive_all', poznamka: reason }, function(r) {
                r = (r || '').trim();
                if (r.indexOf('OK') === 0) { filters.rejected = false; safeReload(); }
                else sysAlert(r || 'Chyba', 'danger');
            });
        }, "Odledovat vše", "btn-success");
    });

    $(document).on('click', '.btn-show-led-offers', function(e) {
        e.preventDefault(); e.stopPropagation();
        var reqId = $(this).data('req-id');
        filters.rejected = true;
        filters.search = '#' + reqId;
        applyFilters();
        $('#searchInput').val('#' + reqId);
    });

    $(document).on('click', '.btn-delete-req', function(e) {
        e.stopPropagation();
        $('#mCancelReqId').val($(this).data('id'));
        $('#mCancelReqReason').val('');
        $('#mCancelReqModal').modal('show');
    });

    $(document).on('click', '#btnOcekavaneVzorky', function() {
        $('#mOcekavaneVzorky').modal('show');
    });

    function stavBoardEsc(s) {
        return $('<div/>').text(s == null ? '' : String(s)).html();
    }
    function stavBoardFmtWhen(iso) {
        if (!iso) return '—';
        var d = new Date(String(iso).replace(' ', 'T'));
        if (isNaN(d.getTime())) return stavBoardEsc(iso);
        return d.getDate() + '.' + (d.getMonth() + 1) + '.' + d.getFullYear();
    }
    function stavBoardReqLink(reqId, label) {
        return '<a href="#" class="btn-open-detail" data-id="' + parseInt(reqId, 10) + '" data-dismiss="modal">'
            + stavBoardEsc(label || ('#' + reqId)) + '</a>';
    }
    function renderStavBoard(data) {
        var ph = data.phases || {};
        var f3warn = (parseInt(ph['3'], 10) || 0) === 0;
        var html = '';
        html += '<div class="stav-board">';
        html += '<p class="stav-board-meta text-muted">Stav k ' + stavBoardEsc(data.generated_at || '')
            + ' · aktivní nabídky: <strong>' + (ph.total || 0) + '</strong></p>';

        html += '<div class="stav-board-section"><h5>Fáze teď</h5>';
        html += '<div class="stav-board-phases">';
        html += '<div class="stav-board-phase"><span class="stav-board-phase-n">' + (ph['1'] || 0) + '</span><span class="stav-board-phase-l">1. Výběr</span></div>';
        html += '<div class="stav-board-phase"><span class="stav-board-phase-n">' + (ph['2'] || 0) + '</span><span class="stav-board-phase-l">2. Dokumenty</span></div>';
        html += '<div class="stav-board-phase' + (f3warn ? ' is-empty' : '') + '"><span class="stav-board-phase-n">' + (ph['3'] || 0) + '</span><span class="stav-board-phase-l">3. Testování</span></div>';
        html += '</div>';
        if (f3warn) {
            html += '<p class="stav-board-hint text-warning"><i class="glyphicon glyphicon-info-sign"></i> 3. fáze je prázdná — patří sem až OBJEDNÁNO / DORAZILO (ne samotné KVALITA OK).</p>';
        }
        html += '</div>';

        html += '<div class="stav-board-section"><h5>Stavy nabídek</h5>';
        html += '<table class="table table-condensed stav-board-table"><thead><tr><th>Stav</th><th class="text-right">Počet</th></tr></thead><tbody>';
        (data.statuses || []).forEach(function(s) {
            html += '<tr><td><span class="text-muted">#' + s.id + '</span> ' + stavBoardEsc(s.label) + '</td>'
                + '<td class="text-right"><strong>' + s.count + '</strong></td></tr>';
        });
        if (!(data.statuses || []).length) {
            html += '<tr><td colspan="2" class="text-muted">Žádné aktivní nabídky.</td></tr>';
        }
        html += '</tbody></table></div>';

        var ko = data.kvalita_ok || {};
        html += '<div class="stav-board-section"><h5>KVALITA OK <span class="badge">' + (ko.total || 0) + '</span></h5>';
        html += '<p class="stav-board-hint text-muted">Historie přechodů na stav 13 (celkem ' + (ko.total || 0) + ').</p>';
        html += '<table class="table table-condensed stav-board-table"><thead><tr><th>Kdy</th><th>Požadavek</th><th>Kdo</th><th>Teď</th></tr></thead><tbody>';
        (ko.recent || []).forEach(function(r) {
            html += '<tr><td style="white-space:nowrap;">' + stavBoardFmtWhen(r.when) + '</td>'
                + '<td>' + stavBoardReqLink(r.req_id, '#' + r.req_id) + ' '
                + stavBoardEsc(r.surovina) + '<div class="text-muted" style="font-size:11px;">nab. #' + r.offer_id
                + (r.dodavatel ? ' · ' + stavBoardEsc(r.dodavatel) : '') + '</div></td>'
                + '<td>' + stavBoardEsc(r.who) + '</td>'
                + '<td>' + stavBoardEsc(r.cur_status_label) + '</td></tr>';
        });
        if (!(ko.recent || []).length) {
            html += '<tr><td colspan="4" class="text-muted">Zatím žádné KVALITA OK.</td></tr>';
        }
        html += '</tbody></table></div>';

        var notes = data.notes || {};
        html += '<div class="stav-board-section"><h5>Pozoruhodnosti</h5><ul class="stav-board-notes">';
        html += '<li>Čeká na kvalitu (stav 12): <strong>' + (notes.wait_kvalita_count || 0) + '</strong></li>';
        html += '<li>Nutri OK — čeká OBJEDNÁNO (stav 8): <strong>' + (notes.wait_objednano_count || 0) + '</strong>';
        if ((notes.wait_objednano || []).length) {
            html += '<div class="stav-board-mini">';
            notes.wait_objednano.forEach(function(r) {
                html += '<div>' + stavBoardReqLink(r.req_id, '#' + r.req_id) + ' ' + stavBoardEsc(r.surovina)
                    + ' <span class="text-muted">· nab. #' + r.offer_id + '</span></div>';
            });
            html += '</div>';
        }
        html += '</li>';
        html += '<li>Vzorek dorazil, ale ještě ne 3. fáze: <strong>' + (notes.dorazil_not_faze3_count || 0) + '</strong></li>';
        html += '</ul></div>';

        html += '</div>';
        return html;
    }

    function openWfMapaModal(highlightStatus) {
        var $modal = $('#mWfMapa');
        if (!$modal.length) {
            if (typeof sysAlert === 'function') {
                sysAlert('Mapa stavů je zatím jen na DEV.', 'info');
            }
            return;
        }
        var st = highlightStatus != null && highlightStatus !== '' ? parseInt(highlightStatus, 10) : null;
        var $nodes = $modal.find('.wf-mapa-step');
        $nodes.removeClass('is-current');
        if (st && !isNaN(st)) {
            // Preferuj kartu, která odpovídá „teď dělat“ — server ji už označil při renderu;
            // při otevření z detailu znovu zvýrazni podle data-status / větví.
            $nodes.each(function() {
                var n = parseInt($(this).attr('data-status') || '', 10);
                if (!n) return;
                if (n === st || (st === 4 && n === 10) || (st === 7 && n === 5)) {
                    $(this).addClass('is-current');
                }
            });
        }
        // Nad detail modalem (Bootstrap stack)
        $modal.one('shown.bs.modal', function() {
            var z = 1060;
            $modal.css('z-index', z);
            $('.modal-backdrop').last().css('z-index', z - 10);
        });
        $modal.modal('show');
    }

    $(document).on('click', '#btnWfMapa', function() {
        openWfMapaModal(null);
    });
    $(document).on('click', '.btn-wf-mapa-open', function(e) {
        e.preventDefault();
        e.stopPropagation();
        openWfMapaModal($(this).data('status'));
    });

    $(document).on('click', '#btnStavBoard', function() {
        var $body = $('#mStavBoardBody');
        $body.html('<p class="text-muted" style="margin:0;">Načítám…</p>');
        $('#mStavBoard').modal('show');
        $.getJSON('includes/ajax_board_stav.php')
            .done(function(data) {
                if (!data || !data.ok) {
                    $body.html('<div class="alert alert-danger" style="margin:0;">'
                        + stavBoardEsc((data && data.error) || 'Nepodařilo se načíst přehled.') + '</div>');
                    return;
                }
                $body.html(renderStavBoard(data));
            })
            .fail(function() {
                $body.html('<div class="alert alert-danger" style="margin:0;">Chyba spojení při načítání přehledu.</div>');
            });
    });

    $(document).on('change', '.input-doruceni', function(e) {
        e.stopPropagation();
        var $inp = $(this);
        var id = $inp.data('id');
        var datum = ($inp.val() || '').trim();
        $.post('includes/ajax_set_doruceni.php', { id: id, datum: datum }, function(res) {
            if (typeof res === 'string') {
                try { res = JSON.parse(res); } catch (err) { res = null; }
            }
            if (!res || !res.ok) {
                if (typeof sysAlert === 'function') {
                    sysAlert((res && res.error) || 'Uložení termínu selhalo.', 'danger');
                }
                return;
            }
            safeReload({ forceBoard: true });
        }).fail(function() {
            if (typeof sysAlert === 'function') sysAlert('Chyba spojení při ukládání termínu.', 'danger');
        });
    });
    $(document).on('click', '.input-doruceni', function(e) {
        e.stopPropagation();
    });

    // --- Inline komentáře ---
    $(document).on('click', '.btn-inline-comment', function() {
        var btn = $(this), id = btn.data('id'), type = btn.data('type'), urgent = btn.data('urgent') || 0;
        var text = $('.inline-comment-text[data-id="'+id+'"][data-type="'+type+'"]').val().trim();
        if (!text) return;
        btn.prop('disabled', true);
        var $compose = btn.closest('.chat-flex-container, .kf-chat-compose');
        var $thread = $compose.prevAll('.hist-thread, .offer-comments-wrapper, .offer-sys-msg-container').first();
        if (!$thread.length) {
            $thread = btn.closest('.kf-chat');
        }
        if ($thread.length) {
            markHistoryThreadRead($thread, { skipPost: true });
        }
        $.post('includes/ajax_add_comment.php', { id_entity: id, typ_entity: type, text: text, is_urgent: urgent }, function(r) {
            if (r.trim() === "OK") safeReload();
            else { if (typeof sysAlert === "function") sysAlert(r, "danger"); else alert(r); btn.prop('disabled', false); }
        });
    });

    $(document).on('keypress', '.inline-comment-text', function(e) {
        if(e.which == 13) $('.btn-inline-comment[data-id="'+$(this).data('id')+'"][data-type="'+$(this).data('type')+'"][data-urgent="0"]').click();
    });

    // --- Přiřazení nákupčího k požadavku ---
    function getCurrentUid() {
        return parseInt($('body').data('current-uid') || 0, 10);
    }

    $(document).on('click', '.btn-claim-request', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var b = $(this);
        var reqId = b.data('id');
        var resitelId = parseInt(b.data('resitel-id') || 0, 10);
        var resitelJmeno = (b.data('resitel-jmeno') || '').toString().trim();
        var currentUid = getCurrentUid();
        var msg;

        if (resitelId > 0 && resitelId !== currentUid) {
            msg = 'Požadavek aktuálně řeší ' + (resitelJmeno || 'jiný nákupčí') + '.\n\nOpravdu ho chcete převzít?';
        } else {
            msg = 'Převzít tento požadavek k řešení?';
        }
        if (!confirm(msg)) return;

        b.prop('disabled', true);
        $.post('includes/ajax_claim_request.php', { id: reqId }, function(r) {
            if (r.trim() === 'OK') {
                reloadRequestDetailIfOpen();
                safeReload();
            } else {
                if (typeof sysAlert === 'function') sysAlert(r, 'danger'); else alert(r);
                b.prop('disabled', false);
            }
        });
    });

    $(document).on('click', '.btn-release-request', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var b = $(this);
        if (!confirm('Opravdu chcete uvolnit tento požadavek? (Vzdávám to)')) return;

        b.prop('disabled', true);
        $.post('includes/ajax_release_request.php', { id: b.data('id') }, function(r) {
            if (r.trim() === 'OK') {
                reloadRequestDetailIfOpen();
                safeReload();
            } else {
                if (typeof sysAlert === 'function') sysAlert(r, 'danger'); else alert(r);
                b.prop('disabled', false);
            }
        });
    });

    // --- Práce s nabídkou (Cenotvorba, měny) ---
    function applyMNNDoprava(val) {
        var presets = { '10': 1, '15': 1, '20': 1, '25': 1 };
        var raw = (val === null || val === undefined) ? '' : String(val).replace(',', '.').trim();
        $('#mNNDopravaHint').remove();
        if (!raw || !(parseFloat(raw) > 0)) {
            $('#mNNDoprava, #mNNDopravaCustom').val('');
            $('#mNNDopravaCustomWrapper').hide();
            return;
        }
        var num = parseFloat(raw);
        var key = (Math.abs(num - Math.round(num)) < 0.001) ? String(Math.round(num)) : '';
        if (key && presets[key]) {
            $('#mNNDoprava').val(key);
            $('#mNNDopravaCustom').val('');
            $('#mNNDopravaCustomWrapper').hide();
        } else {
            $('#mNNDoprava').val('custom');
            $('#mNNDopravaCustom').val(num);
            $('#mNNDopravaCustomWrapper').show();
        }
        $('#mNNDopravaWrapper').prepend(
            '<div id="mNNDopravaHint" class="small" style="color:#337ab7;margin-bottom:6px;">' +
            '<i class="glyphicon glyphicon-info-sign"></i> Aktuálně nastaveno: <strong>' +
            String(num).replace('.', ',') + ' Kč/MJ</strong></div>'
        );
    }

    function applyMNNLhuta(days) {
        var presets = { '14': 1, '28': 1, '42': 1, '56': 1, '84': 1, '112': 1 };
        var n = parseInt(days, 10) || 0;
        if (n <= 0) {
            $('#mNNLhuta').val('');
            $('#mNNLhutaCustom').val('');
            $('#mNNLhutaCustomWrapper').hide();
            return;
        }
        var key = String(n);
        if (presets[key]) {
            $('#mNNLhuta').val(key);
            $('#mNNLhutaCustom').val('');
            $('#mNNLhutaCustomWrapper').hide();
        } else {
            $('#mNNLhuta').val('custom');
            $('#mNNLhutaCustom').val(n);
            $('#mNNLhutaCustomWrapper').show();
        }
    }

    function readMNNLhutaDays() {
        var v = $('#mNNLhuta').val();
        if (!v) return '';
        if (v === 'custom') {
            var c = parseInt($('#mNNLhutaCustom').val(), 10) || 0;
            return c > 0 ? String(c) : '';
        }
        return v;
    }

    $(document).on('click', '.btn-edit-offer', function() {
        var b = $(this);
        var fromVzorek = String(b.data('from-vzorek') || '0') === '1';
        $('#mNN').attr('data-mode', 'edit').attr('data-from-vzorek', fromVzorek ? '1' : '0');
        $('#mNN .modal-title').html(fromVzorek
            ? '<i class="glyphicon glyphicon-share-alt"></i> Dohnat nabídku (VZOREK MÁME)'
            : '<i class="glyphicon glyphicon-pencil"></i> Upravit nabídku');
        $('#mNNSave').text(fromVzorek ? 'DOHNAT / ULOŽIT' : 'ULOŽIT ZMĚNY').addClass('btn-warning').removeClass('btn-primary');
        $('#mNNId').val(b.data('id'));
        $('#mNNDod').val(b.data('dodavatel')).trigger('change');
        $('#mNNCena').val(b.data('cena'));
        $('#mNNMena').val(b.data('mena') || 'CZK').trigger('change');
        $('#mNNMoqQty').val(b.data('moq-qty'));
        $('#mNNMoqMj').val(b.data('moq-mj'));
        $('#mNNPozn').val('');
        if (b.data('moq-qty') !== "") $('#mNNMoqMjWrapper').show(); else $('#mNNMoqMjWrapper').hide();
        if (fromVzorek) {
            $('#mNNBezCeny').prop('checked', false);
            $('#mNNBezCenyWrapper').show();
            toggleMNNBezCeny();
        } else {
            $('#mNNBezCenyWrapper').hide();
            $('#mNNCena').prop('disabled', false);
        }
        $('#mNN').data('pending-dopravne', b.data('dopravne'));
        $('#mNN').data('pending-lhuta', b.data('lhuta'));
        $('#mNN').modal('show');
    });

    $(document).on('click', '.btn-add-offer', function() {
        $('#mNN').attr('data-mode', 'add').attr('data-from-vzorek', '0').data('pending-dopravne', null).data('pending-lhuta', null);
        $('#mNN .modal-title').html('<i class="glyphicon glyphicon-plus"></i> Nová nabídka');
        $('#mNNSave').text('Uložit nabídku').addClass('btn-primary').removeClass('btn-warning');
        $('#mNNId').val($(this).data('id'));
        $('#mNNCena, #mNNMoqQty, #mNNPozn').val('');
        $('#mNNDod').val('').trigger('change');
        $('#mNNMena').val('CZK').trigger('change');
        $('#mNNMoqMjWrapper').hide();
        $('#mNNBezCeny').prop('checked', false);
        $('#mNNBezCenyWrapper').show();
        toggleMNNBezCeny();
        $('#mNN').modal('show');
    });

    $(document).on('click', '.btn-add-sample-offer', function() {
        var $b = $(this);
        var reqId = $b.data('id');
        var sur = $b.attr('data-sur') || $b.data('sur') || '';
        $('#mSampleReqId').val(reqId);
        $('#mSampleReqName').text(sur || '—');
        $('#mSampleReqNum').text(reqId ? ('#' + reqId) : '');

        var certDefs = [
            { key: 'bio', cls: 'badge-bio', icon: 'glyphicon-leaf', label: 'BIO' },
            { key: 'vegan', cls: 'badge-vegan', icon: 'glyphicon-apple', label: 'Vegan' },
            { key: 'bezlepek', cls: 'badge-bezlepek', icon: 'glyphicon-grain', label: 'Bezlepek' },
            { key: 'kosher', cls: 'badge-kosher', icon: '', label: 'Kosher' },
            { key: 'halal', cls: 'badge-halal', icon: '', label: 'Halal' }
        ];
        var html = '';
        certDefs.forEach(function(c) {
            if (String($b.attr('data-' + c.key) || $b.data(c.key) || '0') === '1') {
                html += '<span class="badge-modern ' + c.cls + '" style="font-size:13px;padding:6px 10px;">'
                    + (c.icon ? '<i class="glyphicon ' + c.icon + '"></i> ' : '')
                    + c.label + '</span>';
            }
        });
        if (html) {
            $('#mSampleCerts').html(html);
            $('#mSampleCertsWrap').show();
            $('#mSampleCertsNone').hide();
        } else {
            $('#mSampleCerts').empty();
            $('#mSampleCertsWrap').hide();
            $('#mSampleCertsNone').show();
        }

        $('#mSampleNazev, #mSampleSarze, #mSampleExpirace, #mSamplePozn').val('');
        if (typeof $.fn.select2 !== 'undefined') {
            if (!$('#mSampleDod').hasClass('select2-hidden-accessible')) {
                $('#mSampleDod').select2({
                    dropdownParent: $('#mSampleOffer'),
                    tags: true,
                    placeholder: 'Napište nebo vyberte…',
                    allowClear: true
                });
            }
        }
        $('#mSampleDod').val('').trigger('change');
        $('#mSampleOffer').modal('show');
    });

    $('#mSampleSave').on('click', function() {
        var id = $('#mSampleReqId').val();
        var d = ($('#mSampleDod').val() || '').trim();
        var nazev = ($('#mSampleNazev').val() || '').trim();
        if (!d) { sysAlert('Zadejte dodavatele z etikety.', 'warning'); return; }
        if (!nazev) { sysAlert('Zadejte přesný název na obalu.', 'warning'); return; }
        var btn = $(this).prop('disabled', true).text('Ukládám…');
        $.post('includes/ajax_add_sample_offer.php', {
            id_pozadavek: id,
            dodavatel_raw: d,
            nazev_na_etikete: nazev,
            sarze: $('#mSampleSarze').val() || '',
            expirace: $('#mSampleExpirace').val() || '',
            poznamka: $('#mSamplePozn').val() || ''
        }, function(r) {
            btn.prop('disabled', false).text('ULOŽIT VZOREK MÁME');
            if ((r || '').trim() === 'OK') {
                $('#mSampleOffer').modal('hide');
                safeReload();
            } else {
                sysAlert(r || 'Chyba uložení.', 'danger');
            }
        }).fail(function() {
            btn.prop('disabled', false).text('ULOŽIT VZOREK MÁME');
            sysAlert('Síťová chyba.', 'danger');
        });
    });

    function toggleMNNBezCeny() {
        var bez = $('#mNNBezCeny').is(':checked');
        if (bez) {
            $('#mNNCena').val('').prop('disabled', true);
            $('#mNNDopravaWrapper').hide();
        } else {
            $('#mNNCena').prop('disabled', false);
        }
    }

    $('#mNNBezCeny').on('change', toggleMNNBezCeny);

    $('#mNNCena, #mNNMena').on('input change', function() {
        if ($('#mNNBezCeny').is(':checked')) return;
        var cena = parseFloat($('#mNNCena').val()) || 0, mena = $('#mNNMena').val();
        if (cena > 0) $('#mNNDopravaWrapper').slideDown(200); else $('#mNNDopravaWrapper').slideUp(200);
        if ((mena === 'EUR' || mena === 'USD') && cena > 0) {
            var czk = cena * ((mena === 'EUR') ? CNB_EUR_RATE : CNB_USD_RATE);
            $('#mNNCzkCalc').text(czk.toFixed(2));
            $('#mNNKurzInfo').slideDown(200);
        } else $('#mNNKurzInfo').slideUp(200);
    });

    $('#mNNDoprava').on('change', function() {
        if ($(this).val() === 'custom') $('#mNNDopravaCustomWrapper').slideDown(200); else $('#mNNDopravaCustomWrapper').slideUp(200);
    });

    $('#mNNLhuta').on('change', function() {
        if ($(this).val() === 'custom') $('#mNNLhutaCustomWrapper').slideDown(200); else $('#mNNLhutaCustomWrapper').slideUp(200);
    });

    $('#mNN').on('show.bs.modal', function () {
        var mode = $(this).attr('data-mode');
        $('#mNNDopravaHint').remove();
        if (mode === 'add') {
            $('#mNNDoprava, #mNNDopravaCustom').val('');
            $('#mNNDopravaWrapper, #mNNDopravaCustomWrapper, #mNNKurzInfo').hide();
            $('#mNNMena').val('CZK');
            applyMNNLhuta(0);
            return;
        }
        // edit: předvyplnit dopravné + lhůtu z nabídky
        var pending = $(this).data('pending-dopravne');
        applyMNNDoprava(pending);
        applyMNNLhuta($(this).data('pending-lhuta'));
        var cena = parseFloat($('#mNNCena').val()) || 0;
        if (cena > 0) {
            $('#mNNDopravaWrapper').show();
        } else {
            $('#mNNDopravaWrapper').hide();
        }
        $('#mNNCena, #mNNMena').trigger('change');
    });

    $(document).on('input', '#mNNMoqQty', function() {
        if ($(this).val() !== "") $('#mNNMoqMjWrapper').fadeIn(200); else $('#mNNMoqMjWrapper').fadeOut(200);
    });

    // --- Práce s Požadavkem (Úprava, rušení) ---
    $(document).on('click', '.btn-edit-req', function() {
        var b = $(this);
        $('#mEditReqId').val(b.data('id')); $('#mEditReqTitle').text(b.data('sur'));
        $('#mEditReqBio').prop('checked', b.data('bio') == 1); $('#mEditReqVegan').prop('checked', b.data('vegan') == 1);
        $('#mEditReqBezlepek').prop('checked', b.data('bezlepek') == 1); $('#mEditReqKosher').prop('checked', b.data('kosher') == 1);
        $('#mEditReqHalal').prop('checked', b.data('halal') == 1);         $('#mEditReqPrio').val(b.data('prio'));
        $('#mEditReqMnozstvi').val(b.data('mnozstvi') || '');
        $('#mEditReqMj').val(b.data('mj') || 'kg');
        $('#mEditReqNote').val((b.data('note') === null || b.data('note') === 'null') ? '' : b.data('note'));
        var zakIdsRaw = b.data('zakaznici-ids'), selectedIds = (zakIdsRaw && zakIdsRaw.toString().trim() !== "") ? zakIdsRaw.toString().split(',') : [];
        $('#mEditReqZakaznici').val(selectedIds).trigger('change');
        var prodIdsRaw = b.data('produkty-ids'), selectedProdIds = (prodIdsRaw && prodIdsRaw.toString().trim() !== "") ? prodIdsRaw.toString().split(',') : [];
        if ($('#mEditReqProdukty').length) {
            $('#mEditReqProdukty').val(selectedProdIds).trigger('change');
        }
        $('#mEditReq').modal('show');
    });

    $('#mEditReqSave').on('click', function() {
        var btn = $(this); btn.prop('disabled', true).text('Ukládám...');
        $.post('includes/ajax_update_request.php', {
            id: $('#mEditReqId').val(), bio: $('#mEditReqBio').is(':checked') ? 1 : 0, vegan: $('#mEditReqVegan').is(':checked') ? 1 : 0,
            bezlepek: $('#mEditReqBezlepek').is(':checked') ? 1 : 0, kosher: $('#mEditReqKosher').is(':checked') ? 1 : 0, halal: $('#mEditReqHalal').is(':checked') ? 1 : 0,
            priorita: $('#mEditReqPrio').val(), mnozstvi: $('#mEditReqMnozstvi').val(), mj: $('#mEditReqMj').val(),
            poznamka: $('#mEditReqNote').val(), zakaznici: $('#mEditReqZakaznici').val(),
            produkty: $('#mEditReqProdukty').length ? ($('#mEditReqProdukty').val() || []) : []
        }, function(r) {
            if(r.trim() == "OK") { $('#mEditReq').modal('hide'); safeReload(); }
            else { if (typeof sysAlert === "function") sysAlert(r, "danger"); else alert(r); }
            btn.prop('disabled', false).text('ULOŽIT ZMĚNY');
        });
    });

    $('#btnOpenCancelReq').click(function() {
        $('#mCancelReqId').val($('#mEditReqId').val()); $('#mCancelReqReason').val('');
        $('#mEditReq').modal('hide');
        setTimeout(function() { $('#mCancelReqModal').modal('show'); }, 400);
    });

    $('#mCancelReqSave').click(function() {
        var reason = $('#mCancelReqReason').val().trim();
        if(!reason) { sysAlert("Vyplňte prosím důvod zrušení.", "warning"); return; }
        $.post('includes/ajax_cancel_request.php', { id: $('#mCancelReqId').val(), poznamka: reason }, function(r) {
            if(r.trim() === "OK") { $('#mCancelReqModal').modal('hide'); safeReload(); }
            else { if (typeof sysAlert === "function") sysAlert(r, "danger"); else alert(r); }
        });
    });

    $('#mAddReqSave').on('click', function() {
        submitAddRequest(null, $(this));
    });

    $('#btnDupAppend').on('click', function() {
        if (!pendingNewRequest) return;
        var existId = $('#mDuplicateWarning').data('exist-id');
        var btn = $(this).prop('disabled', true);
        $.post('includes/ajax_append_request_links.php', {
            id: existId,
            zakaznici: pendingNewRequest.zakaznici || [],
            produkty: pendingNewRequest.produkty || []
        }, function(r) {
            btn.prop('disabled', false);
            if ((r || '').trim() === 'OK') {
                $('#mDuplicateWarning').modal('hide');
                pendingNewRequest = null;
                safeReload();
            } else {
                if (typeof sysAlert === 'function') sysAlert(r, 'danger'); else alert(r);
            }
        });
    });

    $('#btnDupForce').on('click', function() {
        if (!pendingNewRequest) return;
        $('#mDuplicateWarning').modal('hide');
        var payload = pendingNewRequest;
        payload.force_create = 1;
        var btn = $('#mAddReqSave');
        btn.prop('disabled', true).text('Zakládám...');
        $.post('includes/ajax_add_request.php', payload, function(r) {
            handleAddRequestResponse(r, btn, '#mAddReq');
        }).fail(function() {
            if (typeof sysAlert === 'function') sysAlert('Chyba spojení při zakládání požadavku.', 'danger');
            resetAddRequestSaveBtn(btn);
        });
    });

    $('#btnDupGoTo').on('click', function() {
        var existId = $('#mDuplicateWarning').data('exist-id');
        $('#mDuplicateWarning').modal('hide');
        pendingNewRequest = null;
        if (existId) {
            filters.search = '#' + existId;
            $('#searchInput').val('#' + existId);
            applyFilters();
            var $card = $('.req-card[data-req-id="' + existId + '"]');
            if ($card.length) {
                $('html, body').animate({ scrollTop: $card.offset().top - 120 }, 300);
            }
        }
    });

    // --- Změny stavů a workflow ---
    $(document).on('click', '.btn-prompt-qty-note', function() {
        var b = $(this);
        $('#mQNId').val(b.data('id'));
        $('#mQNStatus').val(b.data('status'));
        // Prefill ze stávajících faktů (druhé CENA OK po úpravě ceny)
        var qty = b.attr('data-qty') || b.data('qty') || '';
        var note = b.attr('data-note') || b.data('note') || '';
        $('#mQNQty').val(qty);
        $('#mQNNote').val(note);
        $('#mQtyNote').modal('show');
    });

    $('#mQNSave').on('click', function() {
        // Množství u CENA OK nepovinné — hodí se až k objednání / 2. testu
        var qty = $('#mQNQty').val().trim();
        var btn = $(this); btn.prop('disabled', true).text('Ukládám...');
        $.post('includes/update_status_nabidka.php', { id: $('#mQNId').val(), status: $('#mQNStatus').val(), qty: qty, poznamka: $('#mQNNote').val() }, function(r) {
            var msg = (typeof r === 'string') ? r.trim() : '';
            if (msg && msg.indexOf('Nelze') === 0) {
                if (typeof sysAlert === 'function') sysAlert(msg, 'danger'); else alert(msg);
                btn.prop('disabled', false).text('Potvrdit schválení');
                return;
            }
            $('#mQtyNote').modal('hide'); btn.prop('disabled', false).text('Potvrdit schválení'); safeReload();
        });
    });

    $(document).on('click', '.btn-mark-sample-arrived', function(e) {
        e.preventDefault();
        var btn = $(this);
        var id = btn.data('id');
        var early = btn.hasClass('btn-link') || btn.data('early') == 1;
        var ask = early
            ? 'Označit <b>předčasné</b> dorazení?<br><small class="text-muted">Zaznamená se fyzické dorazení. Do <b>3. sloupce</b> (testování) nabídka přijde až po <b>KVALITA OK</b> (TDS) — předtím zůstane ve 2. fázi.</small>'
            : 'Označit, že fyzický vzorek dorazil?';
        sysConfirm(ask, function() {
            btn.prop('disabled', true).html('<i class="glyphicon glyphicon-refresh spinning"></i>');
            $.post('includes/ajax_mark_sample_arrived.php', { id: id }, function(r) {
                var msg = (typeof r === 'string') ? r.trim() : '';
                if (msg && msg !== 'OK') {
                    if (typeof sysAlert === 'function') sysAlert(msg, 'danger'); else alert(msg);
                }
                safeReload();
            }).fail(function() {
                if (typeof sysAlert === 'function') sysAlert('Chyba spojení.', 'danger');
                safeReload();
            });
        }, early ? 'Ano, dorazilo předčasně' : 'Ano, dorazil', early ? 'btn-warning' : 'btn-primary');
    });

    $(document).on('click', '.btn-krabice-add', function(e) {
        e.preventDefault();
        var reqId = $(this).data('req');
        sysPrompt('Krabice od bot — fyzický vzorek bez známého dodavatele.<br><small class="text-muted">Volitelná poznámka (štítek, kde leží…)</small>', function(note) {
            $.post('includes/ajax_krabice.php', { action: 'add', req_id: reqId, poznamka: note || '' }, function(r) {
                var msg = (typeof r === 'string') ? r.trim() : '';
                if (msg && msg !== 'OK') {
                    if (typeof sysAlert === 'function') sysAlert(msg, 'danger'); else alert(msg);
                    return;
                }
                safeReload();
            });
        });
    });

    $(document).on('click', '.btn-krabice-assign', function(e) {
        e.preventDefault();
        var reqId = $(this).data('req');
        var $sel = $(this).closest('.rd-krabice-actions').find('.rd-krabice-offer-select');
        var offerId = $sel.val();
        if (!offerId) {
            if (typeof sysAlert === 'function') sysAlert('Vyberte nabídku.', 'warning');
            return;
        }
        var label = $sel.find('option:selected').text();
        sysConfirm('Přiřadit vzorek z krabice k nabídce <b>' + $('<div>').text(label).html() + '</b>?', function() {
            $.post('includes/ajax_krabice.php', { action: 'assign', req_id: reqId, offer_id: offerId }, function(r) {
                var msg = (typeof r === 'string') ? r.trim() : '';
                if (msg && msg !== 'OK') {
                    if (typeof sysAlert === 'function') sysAlert(msg, 'danger'); else alert(msg);
                    return;
                }
                safeReload();
            });
        }, 'Přiřadit', 'btn-success');
    });

    $(document).on('click', '.btn-krabice-discard', function(e) {
        e.preventDefault();
        var reqId = $(this).data('req');
        sysPrompt('Vyřadit vzorek z krabice od bot?<br><small class="text-muted">Volitelný důvod (nerozklíčováno → koš)</small>', function(note) {
            $.post('includes/ajax_krabice.php', { action: 'discard', req_id: reqId, poznamka: note || '' }, function(r) {
                var msg = (typeof r === 'string') ? r.trim() : '';
                if (msg && msg !== 'OK') {
                    if (typeof sysAlert === 'function') sysAlert(msg, 'danger'); else alert(msg);
                    return;
                }
                safeReload();
            });
        });
    });

    $(document).on('click', '.krabice-row, .krabice-row .btn-open-req-detail', function(e) {
        var $row = $(this).closest('.krabice-row');
        var id = $row.data('req-id') || $(this).data('id');
        if (!id) return;
        e.preventDefault();
        e.stopPropagation();
        if (typeof openRequestDetail === 'function') {
            openRequestDetail(id);
        } else {
            window.location.href = 'index.php?Pozadavek=1&req_id=' + id;
        }
    });

    $(document).on('click', '.btn-wf-direct, .btn-wf-check', function(e) {
        e.preventDefault();
        var btn = $(this);
        var newStatus = btn.data('status');
        var runPost = function() {
            btn.prop('disabled', true).html('<i class="glyphicon glyphicon-refresh spinning"></i>');
            $.post('includes/update_status_nabidka.php', { id: btn.data('id'), status: newStatus, poznamka: 'Systémová akce: ' + (btn.data('label') || 'TEST OK') }, function(r) {
                var msg = (typeof r === 'string') ? r.trim() : '';
                if (msg && (msg.indexOf('Nelze') === 0 || msg.indexOf('Chyba') === 0)) {
                    if (typeof sysAlert === 'function') sysAlert(msg, 'danger'); else alert(msg);
                    safeReload();
                    return;
                }
                if (parseInt(newStatus, 10) === 6) {
                    var winDone = false;
                    var afterTestOk = function() {
                        safeReload({ closeDetail: true, forceBoard: true });
                    };
                    sysConfirm('Poslat ostatní nabídky tohoto požadavku k ledu?', function() {
                        winDone = true;
                        $.post('includes/ajax_postpone_offer.php', { id: btn.data('id'), action: 'win', poznamka: '' }, afterTestOk);
                    }, 'Ano, ostatní k ledu', 'btn-success');
                    $('#mSystemAlert').one('hidden.bs.modal', function() {
                        if (!winDone) afterTestOk();
                    });
                } else {
                    safeReload();
                }
            });
        };
        // TEST 2 OK bez COA / bez COA OK — jen varování, ne blok
        if (parseInt(newStatus, 10) === 6 && String(btn.data('coa-warn')) === '1') {
            sysConfirm(
                'COA chybí nebo ještě nemá COA OK.<br><small class="text-muted">Pro finální <b>TEST 2 OK</b> je COA doporučené. Malý test raději přes <b>TEST 1 OK</b>.</small><br><br>Přesto uzavřít <b>TEST 2 OK</b>?',
                runPost,
                'Ano, TEST 2 OK i bez COA',
                'btn-warning'
            );
            return;
        }
        runPost();
    });

    $(document).on('click', '.btn-wf-nutri-deferred', function(e) {
        e.preventDefault();
        var btn = $(this);
        btn.prop('disabled', true).html('<i class="glyphicon glyphicon-refresh spinning"></i>');
        $.post('includes/update_status_nabidka.php', {
            id: btn.data('id'),
            status: 'no_change',
            poznamka: 'Nutriční hodnoty schváleny — čeká se na doplnění ceny od Nákupu před objednávkou vzorku'
        }, function() { safeReload(); });
    });

    $(document).on('click', '.btn-prompt-reason', function() {
        var b = $(this); $('#mReasonId').val(b.data('id')); $('#mReasonStatus').val(b.data('status')); $('#mReasonText').val('');
        $('#mReason .modal-header').css('background', b.data('status') == 9 ? '#f0ad4e' : '#d9534f'); $('#mReason').modal('show');
    });

    $('#mReasonSave').on('click', function() {
        var txt = $('#mReasonText').val().trim(); if(!txt) { sysAlert("Zadejte prosím důvod.", "warning"); return; }
        var btn = $(this); btn.prop('disabled', true).text('Ukládám...');
        $.post('includes/update_status_nabidka.php', { id: $('#mReasonId').val(), status: $('#mReasonStatus').val(), poznamka: txt }, function() {
            btn.prop('disabled', false).text('Potvrdit akci');
            var done = false;
            var finish = function() {
                if (done) return;
                done = true;
                safeReload({ forceBoard: true });
            };
            $('#mReason').one('hidden.bs.modal', finish).modal('hide');
            setTimeout(finish, 500);
        });
    });

    $(document).on('click', '.btn-wf-delegace', function(e) {
        e.preventDefault();
        var b = $(this);
        $('#mWfDelegaceId').val(b.data('id'));
        $('#mWfDelegaceKomu').val(b.data('komu') || 'nakup');
        $('#mWfDelegaceDuvod').val('');
        $('#mWorkflowDelegace').modal('show');
    });

    $('#mWfDelegaceSave').on('click', function() {
        var duvod = $('#mWfDelegaceDuvod').val().trim();
        if (!duvod) { sysAlert('Popište, co brání nebo co je potřeba vyřešit.', 'warning'); return; }
        var btn = $(this); btn.prop('disabled', true).text('Ukládám…');
        $.post('includes/ajax_workflow_delegace.php', {
            id_nabidka: $('#mWfDelegaceId').val(),
            komu: $('#mWfDelegaceKomu').val(),
            duvod: duvod,
            action: 'set'
        }, function(r) {
            r = (r || '').trim();
            if (r === 'OK') {
                $('#mWorkflowDelegace').modal('hide');
                safeReload();
            } else {
                sysAlert(r || 'Chyba uložení', 'danger');
            }
            btn.prop('disabled', false).text('Předat úkol');
        }).fail(function() {
            sysAlert('Chyba komunikace se serverem.', 'danger');
            btn.prop('disabled', false).text('Předat úkol');
        });
    });

    $(document).on('click', '.btn-wf-delegace-clear', function(e) {
        e.preventDefault();
        var id = $(this).data('id');
        sysConfirm('Delegace vyřešena — vrátit workflow původnímu oddělení?', function() {
            $.post('includes/ajax_workflow_delegace.php', { id_nabidka: id, action: 'clear' }, function(r) {
                r = (r || '').trim();
                if (r === 'OK') safeReload();
                else sysAlert(r || 'Chyba', 'danger');
            });
        });
    });

    function openQualityOkModal(id, status) {
        $('#mQualId').val(id);
        $('#mQualStatus').val(status || 13);
        $('#mQualMode').val('ok');
        $('#mQualDialog').removeClass('modal-md').addClass('modal-sm');
        $('#mQualHeader').removeClass('header-warning').addClass('header-success');
        $('#mQualityModal .modal-title').html('<i class="glyphicon glyphicon-ok"></i> Schválit TDS');
        $('#mQualBodyOk').show();
        $('#mQualBodyVyhrady').hide();
        $('#mQualVyhradyList').empty();
        $('#mQualSave').removeClass('btn-warning').addClass('btn-success').text('Potvrdit schválení');
        $('#mQualityModal').modal('show');
    }

    function openQualityVyhradyModal(id, status, pendingItems, kind) {
        pendingItems = pendingItems || [];
        kind = kind || 'tds';
        if (!pendingItems.length) {
            if (typeof sysAlert === 'function') {
                sysAlert('Nezaškrtnuté body checklistu se sem doplní automaticky. Nechte aspoň jeden nezaškrtnutý.', 'warning');
            }
            return;
        }
        $('#mQualId').val(id);
        $('#mQualStatus').val(status || 13);
        $('#mQualMode').val(kind === 'coa' ? 'coa_vyhrady' : 'vyhrady');
        $('#mQualDialog').removeClass('modal-sm').addClass('modal-md');
        $('#mQualHeader').removeClass('header-success').addClass('header-warning');
        var title = kind === 'coa' ? 'COA s výhradami' : 'S výhradami';
        $('#mQualityModal .modal-title').html('<i class="glyphicon glyphicon-exclamation-sign"></i> ' + title);
        $('#mQualBodyOk').hide();
        $('#mQualBodyVyhrady').show();
        var $list = $('#mQualVyhradyList').empty();
        pendingItems.forEach(function(it, idx) {
            var sid = it.id || ('step' + idx);
            var lab = it.label || sid;
            $list.append(
                '<div class="form-group" style="margin-bottom:12px;">' +
                '<label style="font-size:12px;font-weight:bold;display:block;margin-bottom:4px;">' + $('<div>').text(lab).html() + '</label>' +
                '<input type="text" class="form-control mQualVyhradaReason" data-step="' + $('<div>').text(sid).html() + '" data-label="' + $('<div>').text(lab).html() + '" placeholder="Proč to nesedí?" />' +
                '</div>'
            );
        });
        $('#mQualSave').removeClass('btn-success').addClass('btn-warning').text('Schválit s výhradami');
        $('#mQualityModal').modal('show');
    }

    function collectPendingSteps($row, kind) {
        kind = kind || 'tds';
        var items = [];
        $row.find('.kf-step[data-kind="' + kind + '"]').not('.is-done').each(function() {
            var $s = $(this);
            items.push({
                id: String($s.data('step') || ''),
                label: String($s.data('label') || $s.find('.kf-step-label').text() || '').trim()
            });
        });
        return items;
    }

    $(document).on('click', '.btn-quality-approve', function() {
        var b = $(this);
        if (b.hasClass('kf-btn-ok') && b.is(':hidden')) return;
        openQualityOkModal(b.data('id'), b.data('status'));
    });

    $(document).on('click', '.btn-quality-vyhrady-board', function() {
        var b = $(this);
        openQualityVyhradyModal(b.data('id'), b.data('status') || 13, [{
            id: 'obecne',
            label: 'Výhrady ke schválení TDS'
        }]);
    });

    $('#mQualSave').on('click', function() {
        var btn = $(this);
        var mode = $('#mQualMode').val() || 'ok';
        var vyhradyItems = [];
        if (mode === 'vyhrady' || mode === 'coa_vyhrady') {
            var missing = false;
            $('#mQualVyhradyList .mQualVyhradaReason').each(function() {
                var note = ($(this).val() || '').trim();
                if (!note) {
                    missing = true;
                    $(this).focus();
                    return false;
                }
                vyhradyItems.push({
                    id: $(this).data('step'),
                    label: $(this).data('label'),
                    note: note
                });
            });
            if (missing || !vyhradyItems.length) {
                if (typeof sysAlert === 'function') sysAlert('Ke každé výhradě doplňte důvod.', 'warning');
                return;
            }
        }
        btn.prop('disabled', true).text('Ukládám...');
        var text = vyhradyItems.map(function(it) {
            return it.label + ': ' + it.note;
        }).join('; ');
        var finishModal = function() {
            btn.prop('disabled', false).text(
                (mode === 'vyhrady' || mode === 'coa_vyhrady') ? 'Schválit s výhradami' : 'Potvrdit schválení'
            );
            var done = false;
            var finish = function() {
                if (done) return;
                done = true;
                safeReload({ forceBoard: true });
            };
            $('#mQualityModal').one('hidden.bs.modal', finish).modal('hide');
            setTimeout(finish, 500);
        };

        if (mode === 'coa_vyhrady') {
            $.post('includes/ajax_coa_action.php', {
                id: $('#mQualId').val(),
                action: 'approve_vyhrady',
                coa_vyhrady_json: JSON.stringify(vyhradyItems)
            }, function(res) {
                if (typeof res === 'string') {
                    try { res = JSON.parse(res); } catch (err) { res = null; }
                }
                if (!res || !res.ok) {
                    btn.prop('disabled', false).text('Schválit s výhradami');
                    if (typeof sysAlert === 'function') {
                        sysAlert((res && res.error) || 'COA s výhradami selhalo.', 'danger');
                    }
                    return;
                }
                finishModal();
            }).fail(function() {
                btn.prop('disabled', false).text('Schválit s výhradami');
                if (typeof sysAlert === 'function') sysAlert('Chyba spojení.', 'danger');
            });
            return;
        }

        var payload = {
            id: $('#mQualId').val(),
            status: $('#mQualStatus').val(),
            poznamka: mode === 'vyhrady'
                ? ('Systémová akce: KVALITA OK s výhradami: ' + text)
                : 'Systémová akce: KVALITA OK (TDS schváleno)',
            kvalita_vyhrady_text: mode === 'vyhrady' ? text : ''
        };
        if (mode === 'vyhrady') {
            payload.kvalita_vyhrady_json = JSON.stringify(vyhradyItems);
        }
        $.post('includes/update_status_nabidka.php', payload, finishModal);
    });

    // --- Nahrávání souborů a zobrazení ---
    function openOfferFilesModal(offerId) {
        $('#mOfferFilesContent').html('<div style="text-align:center; color:#999; padding: 20px;"><i class="glyphicon glyphicon-refresh spinning"></i> Načítám seznam...</div>');
        $('#mOfferFiles').modal('show');
        $.post('includes/ajax_offer_files_modal.php', { id: offerId }, function(data) { $('#mOfferFilesContent').html(data); }).fail(function() { $('#mOfferFilesContent').html('<div class="alert alert-danger">Chyba při načítání souborů ze serveru.</div>'); });
    }

    $(document).on('click', '.btn-open-files-modal', function(e) {
        e.preventDefault();
        openOfferFilesModal($(this).data('id'));
    });

    // Žlutý TDS/COA s výhradami — title na hover + malý modal s textem
    $(document).on('click', '.btn-show-vyhrady', function(e) {
        e.preventDefault();
        var $el = $(this);
        var kind = $el.attr('data-vyhrady-kind') || 'TDS';
        var txt = $el.attr('data-vyhrady') || '';
        var offerId = $el.data('id');
        var safe = $('<div>').text(txt).html().replace(/\n/g, '<br>');
        if (typeof ensureSystemModal === 'function') ensureSystemModal();
        $('#mSystemAlertHeader').css('background-color', '#f0ad4e');
        $('#mSystemAlertTitle').html('<i class="glyphicon glyphicon-exclamation-sign"></i> ' + kind + ' s výhradami');
        $('#mSystemAlertBody').html('<div style="text-align:left;font-size:13px;line-height:1.45;">' + (safe || '<em class="text-muted">Bez detailu.</em>') + '</div>');
        $('#mSystemAlertFooter').html(
            '<div style="display:flex;gap:8px;">' +
            '<button type="button" class="btn btn-default" data-dismiss="modal" style="flex:1;border-radius:8px;font-weight:bold;">Zavřít</button>' +
            '<button type="button" class="btn btn-primary btn-vyhrady-open-files" data-id="' + offerId + '" style="flex:1;border-radius:8px;font-weight:bold;">Soubory</button>' +
            '</div>'
        );
        $('#mSystemAlert').modal('show');
    });

    $(document).on('click', '.btn-vyhrady-open-files', function() {
        var id = $(this).data('id');
        $('#mSystemAlert').one('hidden.bs.modal', function() { openOfferFilesModal(id); }).modal('hide');
    });

    $(document).on('click', '.btn-toggle-upload', function(e) { e.preventDefault(); $('#upload' + $(this).data('target')).slideToggle(); $('#btnDoUpload').slideDown(); });
    $(document).on('change', '#mWFFileLab', function() { if (this.files.length > 0) $('#mWFSarzeBox').slideDown(); else if (!cur.hasLab) $('#mWFSarzeBox').slideUp(); });
    $(document).on('change', '#mWFLhuta', function() {
        if ($(this).val() === 'custom') $('#mWFLhutaCustomWrapper').slideDown(200); else $('#mWFLhutaCustomWrapper').slideUp(200);
    });

    function applyWFLhuta(days) {
        if (!$('#mWFLhuta').length) return;
        var presets = { '14': 1, '28': 1, '42': 1, '56': 1, '84': 1, '112': 1 };
        var n = parseInt(days, 10) || 0;
        if (n <= 0) {
            $('#mWFLhuta').val('');
            $('#mWFLhutaCustom').val('');
            $('#mWFLhutaCustomWrapper').hide();
            return;
        }
        var key = String(n);
        if (presets[key]) {
            $('#mWFLhuta').val(key);
            $('#mWFLhutaCustom').val('');
            $('#mWFLhutaCustomWrapper').hide();
        } else {
            $('#mWFLhuta').val('custom');
            $('#mWFLhutaCustom').val(n);
            $('#mWFLhutaCustomWrapper').show();
        }
    }

    function readWFLhutaDays() {
        if (!$('#mWFLhuta').length) return null;
        var v = $('#mWFLhuta').val();
        if (!v) return '';
        if (v === 'custom') {
            var c = parseInt($('#mWFLhutaCustom').val(), 10) || 0;
            return c > 0 ? String(c) : '';
        }
        return v;
    }

    $(document).on('click', '.btn-wf', function() {
        var b = $(this); cur.id = b.data('id'); cur.st = b.data('status');
        $('#mWFNote').val(''); $('#mWFSarze').val(b.data('sarze') || '');
        $('#mWFFileSpec, #mWFFileLab, #mWFFileOther').val(''); $('#mWFFileStatus').html('');
        $('#btnDoUpload, #uploadTDS, #uploadCOA, #uploadOther').hide();
        $('#mWFQtyBox').toggle(b.data('need-qty') == 1); $('#mWFItemCodeBox').toggle(b.data('final') == 1);
        // Prefill množství, pokud už bylo zadáno dřív
        var wfQty = b.attr('data-qty') || b.data('qty') || '';
        $('#mWFQty').val(b.data('need-qty') == 1 ? wfQty : '');
        applyWFLhuta(b.data('lhuta'));
        var fStr = b.data('files'); cur.hasLab = (fStr && fStr.toString().indexOf('~lab') !== -1);
        var h = { TDS: '', COA: '', Other: '' };
        if (fStr && fStr.toString().length > 0) {
            fStr.toString().split('^').forEach(function(f) {
                if(!f) return; var p = f.split('~');
                var html = '<div style="display:flex; justify-content:space-between; margin-bottom:2px; font-size:11px; background:#f9f9f9; padding:2px 5px; border-radius:3px;"><span><i class="glyphicon glyphicon-file"></i> ' + p[0] + '</span><i class="glyphicon glyphicon-remove text-danger btn-delete-file" style="cursor:pointer;" data-id="'+cur.id+'" data-file="'+f+'"></i></div>';
                if (p[1] === 'spec') h.TDS += html; else if (p[1] === 'lab') h.COA += html; else h.Other += html;
            });
        }
        $('#listTDS').html(h.TDS || '<em class="text-muted small">Žádný</em>'); $('#listCOA').html(h.COA || '<em class="text-muted small">Žádný</em>'); $('#listOther').html(h.Other || '<em class="text-muted small">Žádný</em>');
        if (cur.hasLab || b.data('sarze')) $('#mWFSarzeBox').show(); else $('#mWFSarzeBox').hide(); $('#mWF').modal('show');
    });

    function executeUpload(callback) {
        var fd = new FormData(); fd.append('id_nabidka', cur.id); var hasFiles = false;
        var iS = $('#mWFFileSpec')[0]; for(var i=0; i<iS.files.length; i++) { fd.append('files_spec[]', iS.files[i]); hasFiles=true; }
        var iL = $('#mWFFileLab')[0]; for(var i=0; i<iL.files.length; i++) { fd.append('files_lab[]', iL.files[i]); hasFiles=true; }
        var iO = $('#mWFFileOther')[0]; for(var i=0; i<iO.files.length; i++) { fd.append('files_other[]', iO.files[i]); hasFiles=true; }

        if(!hasFiles) { if(callback) callback(); return; }
        $('#mWFFileStatus').html('<span class="text-info"><i class="glyphicon glyphicon-refresh spinning"></i> Nahrávám...</span>');

        $.ajax({
            url: 'includes/upload_to_nextcloud.php', type: 'POST', data: fd, contentType: false, processData: false,
            success: function(response) {
                if (response.trim() === "OK") {
                    $('#mWFFileStatus').html('<b class="text-success">Nahráno.</b>');
                    $.post('includes/ajax_get_offer_files.php', { id_nabidka: cur.id }, function(data) {
                        try {
                            var json = JSON.parse(data);
                            $('#listTDS').html(json.TDS || '<em class="text-muted small">Žádný</em>'); $('#listCOA').html(json.COA || '<em class="text-muted small">Žádný</em>'); $('#listOther').html(json.Other || '<em class="text-muted small">Žádný</em>');
                            if (json.hasLab) { cur.hasLab = true; $('#mWFSarzeBox').slideDown(); }
                        } catch(e) {}
                    });
                    $('#mWFFileSpec, #mWFFileLab, #mWFFileOther').val(''); $('#btnDoUpload, #uploadTDS, #uploadCOA, #uploadOther').hide();
                    setTimeout(function() { $('#mWFFileStatus').empty(); }, 3000);
                    // Po nahrání souborů rovnou uložit i případnou změnu lhůty
                    var lhuta = readWFLhutaDays();
                    if (lhuta !== null) {
                        $.post('includes/update_status_nabidka.php', {
                            id: cur.id, status: 'no_change', poznamka: '', sarze: $('#mWFSarze').val() || '',
                            dodaci_lhuta_dny: lhuta
                        });
                    }
                    safeReload(); if(callback) callback();
                } else { $('#mWFFileStatus').html('<b class="text-danger">' + response + '</b>'); }
            }
        });
    }

    $('#btnDoUpload').on('click', function() { executeUpload(); });
    $('#mWFSave').on('click', function() {
        var btn = $(this); var sarzeVal = ($('#mWFSarze').val() || '').trim();
        var uploadingCoa = $('#mWFFileLab')[0] && $('#mWFFileLab')[0].files.length > 0;
        var needsSarze = cur.hasLab || uploadingCoa;
        if (needsSarze && !sarzeVal) {
            sysAlert('U COA je povinné číslo šarže (LOT).', 'warning');
            $('#mWFSarzeBox').show();
            $('#mWFSarze').focus();
            return;
        }
        btn.prop('disabled', true).text('Ukládám...');
        executeUpload(function() {
            var payload = { id: cur.id, status: cur.st, poznamka: $('#mWFNote').val(), qty: $('#mWFQty').val(), sarze: sarzeVal };
            var lhuta = readWFLhutaDays();
            if (lhuta !== null) payload.dodaci_lhuta_dny = lhuta;
            $.post('includes/update_status_nabidka.php', payload, function() { $('#mWF').modal('hide'); btn.prop('disabled', false).text('Potvrdit'); safeReload(); });
        });
    });
    $(document).on('click', '.btn-delete-file', function() {
        var fileId = $(this).data('id'), fileName = $(this).data('file');
        sysConfirm("Opravdu chcete smazat tento soubor?", function() { $.post('includes/delete_file.php', { id: fileId, file: fileName }, function() { $('#mWF').modal('hide'); safeReload(); }); });
    });

    // --- Hover souhrn u názvu požadavku ---
    var reqSumHideTimer = null;
    function ensureReqSummaryFloat() {
        var $f = $('#req-summary-float');
        if (!$f.length) {
            $f = $('<div id="req-summary-float" class="req-summary-pop" role="tooltip"></div>').appendTo('body');
        }
        return $f;
    }
    function hideReqSummary() {
        ensureReqSummaryFloat().removeClass('is-open').empty();
    }
    function placeReqSummary($anchor) {
        var $src = $anchor.find('.req-summary-src');
        if (!$src.length) return;
        var $f = ensureReqSummaryFloat();
        $f.html($src.html());
        $f.addClass('is-open');
        var rect = $anchor[0].getBoundingClientRect();
        var pad = 8;
        var w = $f.outerWidth() || 280;
        var h = $f.outerHeight() || 120;
        var left = rect.left;
        if (left + w > window.innerWidth - pad) left = window.innerWidth - w - pad;
        if (left < pad) left = pad;
        var top = rect.bottom + 6;
        if (top + h > window.innerHeight - pad && rect.top - h - 6 > pad) {
            top = rect.top - h - 6;
        }
        $f.css({ top: Math.round(top) + 'px', left: Math.round(left) + 'px' });
    }
    $(document).on('mouseenter', '.req-title-hover', function() {
        clearTimeout(reqSumHideTimer);
        placeReqSummary($(this));
    });
    $(document).on('mouseleave', '.req-title-hover', function() {
        reqSumHideTimer = setTimeout(hideReqSummary, 180);
    });
    $(document).on('mouseenter', '#req-summary-float', function() {
        clearTimeout(reqSumHideTimer);
    });
    $(document).on('mouseleave', '#req-summary-float', function() {
        reqSumHideTimer = setTimeout(hideReqSummary, 120);
    });
    $(window).on('scroll.reqSummary resize.reqSummary', function() {
        if ($('#req-summary-float').hasClass('is-open')) hideReqSummary();
    });

    // --- Otevření detailu požadavku ---
    $(document).on('click', '.btn-open-detail', function(e) {
        if ($(e.target).closest('.btn-edit-req, .btn-delete-req, .btn-ping-purchasing, .btn-urge-task, .btn-toggle-priority, .btn-postpone-req, .btn-revive-req, .btn-digest-snooze, .btn-postpone-offer, .btn-revive-offer, .btn-winning-offer, .btn-show-led-offers, .btn-revive-all-offers').length > 0) return;
        openRequestDetail($(this).data('id'));
    });

    // Souhrn — celý řádek otevře detail (e-mail náhled stále používá odkaz v buňce)
    $(document).on('click', '.digest-row', function(e) {
        if ($(e.target).closest('a, button, input, .btn-edit-offer, .btn-delete-ajax').length) return;
        var reqId = parseInt($(this).data('req-id'), 10);
        if (!reqId || !$('#mReqDetail').length) return;
        e.preventDefault();
        openRequestDetail(reqId);
        window.history.replaceState(null, null, 'index.php?Souhrn=1&req_id=' + reqId);
    });
    $(document).on('keydown', '.digest-row', function(e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            $(this).trigger('click');
        }
    });

    // Archiv — klikací řádky + filtry
    $(document).on('click', '.archiv-row', function(e) {
        if ($(e.target).closest('.no-archiv-detail, a, button, input, .btn-edit-offer, .btn-delete-ajax').length) return;
        var reqId = parseInt($(this).data('req-id'), 10);
        if (!reqId || !$('#mReqDetail').length) return;
        e.preventDefault();
        openRequestDetail(reqId);
        window.history.replaceState(null, null, 'index.php?Archiv=1&req_id=' + reqId);
    });
    $(document).on('keydown', '.archiv-row', function(e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            $(this).trigger('click');
        }
    });

    function applyArchivFilters() {
        if (!$('.archiv-page').length) return;
        var q = ($('#archivSearch').val() || '').toString().toLowerCase().trim();
        var st = $('#archivStatusFilter .archiv-status-btn.active').data('status') || 'bez_ko';
        var showKo = $('#archivShowKo').attr('data-on') === '1';
        var visible = 0;
        var koHidden = 0;
        $('.archiv-row').each(function() {
            var $r = $(this);
            var rowSt = parseInt($r.data('status'), 10);
            var isKo = (rowSt === 5 || rowSt === 7);
            var blob = ($r.data('search') || '').toString();
            var okStatus;
            if (st === 'bez_ko' || st === 'all') {
                if (isKo) {
                    okStatus = showKo;
                    if (!showKo) koHidden++;
                } else {
                    okStatus = true;
                }
            } else {
                okStatus = String(st) === String(rowSt);
            }
            var okSearch = !q || blob.indexOf(q) !== -1;
            var show = okStatus && okSearch;
            $r.toggleClass('is-filtered-out', !show);
            if (show) visible++;
        });
        var countTxt = 'Zobrazeno: ' + visible;
        if (!showKo && koHidden > 0 && (st === 'bez_ko' || st === 'all')) {
            countTxt += ' · skryto KO: ' + koHidden;
        }
        $('#archivFilterCount').text(countTxt);
        $('.archiv-panel').each(function() {
            var n = $(this).find('.archiv-row:not(.is-filtered-out)').length;
            $(this).find('.archiv-panel-count').text(n);
        });
    }

    $(document).on('input', '#archivSearch', applyArchivFilters);
    $(document).on('click', '.archiv-status-btn', function() {
        $('.archiv-status-btn').removeClass('btn-primary active').addClass('btn-default');
        $(this).removeClass('btn-default').addClass('btn-primary active');
        applyArchivFilters();
    });
    $(document).on('click', '#archivShowKo', function() {
        var on = $(this).attr('data-on') !== '1';
        var badge = $(this).find('.badge').prop('outerHTML') || '';
        $(this).attr('data-on', on ? '1' : '0')
            .toggleClass('btn-danger', on)
            .toggleClass('btn-default', !on)
            .html((on
                ? '<i class="glyphicon glyphicon-ban-circle"></i> Skrýt KO'
                : '<i class="glyphicon glyphicon-ban-circle"></i> Zobrazit KO') + (badge ? ' ' + badge : ''));
        applyArchivFilters();
    });
    if ($('.archiv-page').length) applyArchivFilters();

    // Auto-open detail z URL (Archiv i Souhrn)
    $(document).on('click', '.digest-page a[href*="req_id="]', function(e) {
        var match = (this.getAttribute('href') || '').match(/[?&]req_id=(\d+)/);
        if (!match || !$('#mReqDetail').length) return;
        e.preventDefault();
        openRequestDetail(match[1]);
        window.history.replaceState(null, null, 'index.php?Souhrn=1&req_id=' + match[1]);
    });

    $('#mReqDetail').on('hidden.bs.modal', function() {
        if (/[?&]req_id=/.test(window.location.search)) {
            window.history.replaceState(null, null, digestReturnUrl());
        }
    });

    var urlParams = new URLSearchParams(window.location.search);
    var autoOpenId = urlParams.get('req_id');
    if (autoOpenId && $('#mReqDetail').length) {
        var delay = urlParams.has('Souhrn') ? 80 : 500;
        setTimeout(function() {
            openRequestDetail(autoOpenId);
            window.history.replaceState(null, null, digestReturnUrl());
        }, delay);
    }

    // --- Dev Feedback Modál (Původní plovoucí tlačítko na nápady dole) ---
    function loadDevTasks() {
        $('#feedbackList').html('<div class="feedback-msg" style="text-align:center; padding:15px;"><i class="glyphicon glyphicon-refresh spinning"></i> Načítám historii úprav...</div>');
        $.post('includes/ajax_dev_pozadavky.php', { action: 'load' }, function(html) { $('#feedbackList').html(html); });
    }

    // Toto patří původnímu plovoucímu tlačítku dole:
    $(document).on('click', '#btnOpenFeedback', function() { $('#mFeedback').modal('show'); loadDevTasks(); });

    // Toto je náš nový handler pro Novinky nahoře:
    $(document).on('click', '#btnOpenNews', function(e) {
        e.preventDefault();
        $.post('includes/ajax_mark_as_read.php', {}, function() {
            $('#btnOpenNews .badge').text('');
            window.location.href = 'index.php?Aktuality=1';
        });
    });

    $(document).on('click', '#btnSaveFeedback', function() {
        var text = $('#feedbackText').val().trim(); if (!text) return;
        var btn = $(this); btn.prop('disabled', true).text('Odesílám...');
        $.post('includes/ajax_dev_pozadavky.php', { action: 'add', text: text }, function(r) {
            btn.prop('disabled', false).text('Odeslat nápad');
            if (r.trim() === "OK") { $('#feedbackText').val(''); loadDevTasks(); }
            else { if (typeof sysAlert === "function") sysAlert("Chyba: " + r, "danger"); else alert("Chyba: " + r); }
        });
    });

    $(document).on('click', '.btn-update-dev-task', function() {
        var id = $(this).data('id'), newStatus = $(this).data('status'), btn = $(this), reakce = "";
        if (newStatus == 2) {
            reakce = prompt("Uveďte prosím důvod zamítnutí (povinné):");
            if (reakce === null) return;
            if (reakce.trim() === "") { if (typeof sysAlert === "function") sysAlert("Důvod zamítnutí musí být vyplněn!", "warning"); else alert("Důvod zamítnutí musí být vyplněn!"); return; }
        } else {
            reakce = prompt("Můžete přidat krátký komentář (nepovinné):"); if (reakce === null) return;
        }
        btn.prop('disabled', true).text('...');
        $.post('includes/ajax_dev_pozadavky.php', { action: 'update_status', id: id, status: newStatus, reakce: reakce }, function(r) {
            if (r.trim() === "OK") loadDevTasks();
            else { if (typeof sysAlert === "function") sysAlert("Chyba: " + r, "danger"); else alert("Chyba: " + r); btn.prop('disabled', false).text(newStatus == 1 ? '✔ Vyřešit' : '✖ Zamítnout'); }
        });
    });

    // Prvotní aplikace filtrů
    applyFilters();

    // Timer pro automatický reload změn na pozadí
    setInterval(function() {
        if ($('.modal.in').length === 0) {
            $.get('includes/check_changes.php', function(s) { if (s > localLastChange) { localLastChange = s; safeReload(); } });
        }
    }, 2000);

    // =========================================================================
    // AKORDEON ZOOM PRO HISTORII CHATU U NABÍDEK A POŽADAVKŮ
    // =========================================================================
    function markHistoryThreadRead($thread, opts) {
        opts = opts || {};
        if (!$thread || !$thread.length) return;
        var rid = parseInt($thread.attr('data-req-id') || $thread.data('req-id') || 0, 10);
        var nid = parseInt($thread.attr('data-offer-id') || $thread.data('offer-id') || 0, 10);
        if (rid <= 0) {
            var $btn = $thread.find('.btn-mark-hist-read').first();
            if ($btn.length) {
                rid = parseInt($btn.attr('data-req-id') || 0, 10);
                nid = parseInt($btn.attr('data-offer-id') || 0, 10);
            }
        }
        if (rid <= 0 && $thread.closest('.req-card[data-req-id]').length) {
            rid = parseInt($thread.closest('.req-card').attr('data-req-id') || 0, 10);
        }
        if (rid <= 0) return;

        $thread.removeClass('has-unread').attr('data-unread', '0');
        $thread.find('.hist-unread-badge').remove();
        // Inline tools u status řádku nabídky (mimo .hist-thread)
        var oid = parseInt($thread.attr('data-offer-id') || nid || 0, 10);
        var $offer = $thread.closest('.offer-row');
        if ($offer.length) {
            $offer.find('.hist-thread-tools-inline').remove();
        } else if (oid > 0) {
            $('.hist-thread-tools-inline[data-offer-id="' + oid + '"]').remove();
        }
        var $card = $thread.closest('.req-card');
        if ($card.length && !$card.find('.hist-thread.has-unread').length) {
            $card.removeClass('has-unread-chat');
        }
        var $kf = $thread.closest('.kf-chat');
        if ($kf.length) {
            $kf.removeClass('has-unread');
            $kf.find('.hist-unread-badge, .kf-chat-tools').remove();
        }

        if (opts.skipPost) return;
        $.post('includes/ajax_mark_history_read.php', {
            id_pozadavek: rid,
            id_nabidka: nid
        });
    }

    // Obsluha kliknutí na box historie (NABÍDKY i POŽADAVKY)
    $(document).on('click', '.offer-comments-wrapper, .offer-sys-msg-container', function(e) {

        // 1. Ochrana kopírování
        if (window.getSelection().toString().length > 0) {
            return;
        }

        // 2. Ochrana tlačítek
        if ($(e.target).closest('a, button, i, .btn, .chat-del-btn, .history-action-btn, .btn-mark-hist-read').length > 0) {
            return;
        }

        var $this = $(this);
        var isExpanded = $this.hasClass('is-expanded');

        // 3. Zavřít ostatní
        $('.offer-comments-wrapper.is-expanded, .offer-sys-msg-container.is-expanded').removeClass('is-expanded');

        // 4. Rozbalit aktuální
        if (!isExpanded) {
            $this.addClass('is-expanded').css('max-height', '').find('.history-expand-hint').remove();
            markHistoryThreadRead($this);
        } else {
            refreshHistoryPreviews();
        }
    });

    $(document).on('click', '.btn-mark-hist-read', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var $btn = $(this);
        var $thread = $btn.closest('.hist-thread, .offer-comments-wrapper, .offer-sys-msg-container, .kf-chat');
        if (!$thread.length) {
            var oid = parseInt($btn.attr('data-offer-id') || 0, 10);
            var rid = parseInt($btn.attr('data-req-id') || 0, 10);
            if (oid > 0) {
                $thread = $('.hist-thread[data-offer-id="' + oid + '"]').first();
            }
            if (!$thread.length && rid > 0) {
                $thread = $('.hist-thread[data-req-id="' + rid + '"][data-offer-id="0"]').first();
            }
            if (!$thread.length) {
                $thread = $btn.closest('.offer-row').find('.hist-thread').first();
            }
        }
        if ($thread.length) {
            if (!$thread.attr('data-req-id')) {
                $thread.attr('data-req-id', $btn.attr('data-req-id') || 0);
                $thread.attr('data-offer-id', $btn.attr('data-offer-id') || 0);
            }
            markHistoryThreadRead($thread);
        }
    });

    // 5. Automatické zavření klikem mimo
    $(document).on('click', function(e) {
        if ($(e.target).closest('.offer-comments-wrapper, .offer-sys-msg-container').length === 0) {
            var hadExpanded = $('.offer-comments-wrapper.is-expanded, .offer-sys-msg-container.is-expanded').length > 0;
            $('.offer-comments-wrapper.is-expanded, .offer-sys-msg-container.is-expanded').removeClass('is-expanded');
            if (hadExpanded) refreshHistoryPreviews();
        }
    });

    // =========================================================================
    // FRONTA KVALITY — přepínač, bubliny, checklist (re-init po AJAX reloadu)
    // =========================================================================
    var KF_VIEW_KEY = 'vzorky_kvalita_view';

    // Ukotvit Fronta/Plachta + Očekávané vzorky do sticky headeru
    (function pinBoardActionBar() {
        var $bar = $('#board-action-bar');
        var $hdr = $('#sticky-header');
        if ($bar.length && $hdr.length && !$bar.parent().is($hdr)) {
            $hdr.append($bar);
        }
    })();

    function kfFocusCol($col) {
        if (!$col || !$col.length) return;
        var $wrap = $col.closest('.kf-bubbles');
        if ($wrap.length) {
            $wrap.find('.kf-offer-col').removeClass('is-focus');
            $wrap.find('.kf-row').removeClass('is-open').find('.kf-row-body').hide();
            $col.addClass('is-focus');
        }
        var $row = $col.find('.kf-row').first();
        if ($row.hasClass('kf-row-waiting')) return;
        $row.addClass('is-open').find('.kf-row-body').css('display', 'flex');
    }

    function applyKvalitaView(v) {
        var $bar = $('#kvalita-view-bar');
        if (!$bar.length) return;
        // Legacy: fronta_coa → fronta (sloučená fronta TDS+COA)
        if (v === 'fronta_coa') v = 'fronta';
        if (v !== 'fronta' && v !== 'board') v = 'fronta';
        $bar.find('.kf-view-btn').removeClass('btn-success active').addClass('btn-default');
        $bar.find('.kf-view-btn[data-view="' + v + '"]').removeClass('btn-default').addClass('btn-success active');
        $('#kvalita-fronta').hide();
        $bar.find('.kf-hint-fronta').hide();
        if (v === 'fronta') {
            $('#kvalita-fronta').show();
            $bar.find('.kf-hint-fronta').show();
            $('#board-container').hide();
            if (typeof applyFilters === 'function') applyFilters();
        } else {
            $('#board-container').show();
            if (typeof refreshHistoryPreviews === 'function') {
                setTimeout(refreshHistoryPreviews, 50);
            }
            if (typeof applyFilters === 'function') applyFilters();
        }
        try { localStorage.setItem(KF_VIEW_KEY, v); } catch (e) {}
    }

    function kfInitOpenRows($root) {
        $root.find('.kf-bubbles').each(function() {
            var $wrap = $(this);
            var $first = $wrap.find('.kf-offer-col').has('.kf-row:not(.kf-row-waiting)').first();
            if (!$first.length) $first = $wrap.find('.kf-offer-col').first();
            kfFocusCol($first);
        });
        $root.children('.kf-list').children('.kf-row:not(.kf-row-waiting)').each(function() {
            var $row = $(this);
            $row.addClass('is-open').find('.kf-row-body').css('display', 'flex');
        });
    }

    window.refreshKvalitaFrontaUI = function() {
        var $bar = $('#kvalita-view-bar');
        if (!$bar.length) return;
        var def = $bar.data('default') || 'fronta';
        var saved = null;
        try { saved = localStorage.getItem(KF_VIEW_KEY); } catch (e) {}
        if (saved === 'fronta_coa') saved = 'fronta';
        var view = (saved === 'fronta' || saved === 'board') ? saved : def;
        applyKvalitaView(view);
        kfInitOpenRows($('#kvalita-fronta'));
    };

    window.refreshKvalitaFrontaUI();

    $(document).on('click', '#kvalita-view-bar .kf-view-btn', function() {
        applyKvalitaView($(this).data('view'));
    });

    $(document).on('click', '.kf-bubbles .kf-spine', function(e) {
        e.preventDefault();
        e.stopPropagation();
        kfFocusCol($(this).closest('.kf-offer-col'));
    });

    $(document).on('click', '.kf-toggle-row', function(e) {
        e.preventDefault();
        var $row = $(this).closest('.kf-row');
        var $col = $row.closest('.kf-offer-col');
        if ($col.closest('.kf-bubbles').length) {
            kfFocusCol($col);
            return;
        }
        var $list = $row.closest('.kf-list');
        var open = $row.hasClass('is-open');
        $list.children('.kf-row.is-open').not($row).removeClass('is-open').find('.kf-row-body').hide();
        if (!open) {
            $row.addClass('is-open').find('.kf-row-body').css('display', 'flex');
        } else {
            $row.removeClass('is-open').find('.kf-row-body').hide();
        }
    });

    $(document).on('click', '.kf-chat-toggle', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var $chat = $(this).closest('.kf-chat');
        var willOpen = $chat.hasClass('is-collapsed');
        $chat.toggleClass('is-collapsed');
        if (willOpen || !$chat.hasClass('is-collapsed')) {
            if (!$chat.hasClass('is-collapsed') && typeof markHistoryThreadRead === 'function') {
                markHistoryThreadRead($chat);
            }
        }
    });

    $(document).on('click', '#kvalita-fronta .kf-chat-log, #kvalita-fronta .kf-chat-compose', function(e) {
        e.stopPropagation();
        var $chat = $(this).closest('.kf-chat.has-unread');
        if ($chat.length && typeof markHistoryThreadRead === 'function') {
            markHistoryThreadRead($chat);
        }
    });
    $(document).on('click', '#kvalita-fronta .btn-inline-comment', function() {
        try { localStorage.setItem(KF_VIEW_KEY, 'fronta'); } catch (err) {}
    });

    function kfApplyStepMode($btn, mode) {
        $btn.removeClass('is-pending is-done is-vyhrada');
        var $icon = $btn.find('.kf-step-check i');
        $icon.removeClass('glyphicon-unchecked glyphicon-ok glyphicon-exclamation-sign');
        $btn.find('.kf-vyhrada-tag').remove();
        if (mode === 'ok') {
            $btn.addClass('is-done').attr('data-mode', 'ok').attr('aria-pressed', 'true');
            $icon.addClass('glyphicon-ok');
        } else {
            $btn.addClass('is-pending').attr('data-mode', 'pending').attr('aria-pressed', 'false');
            $icon.addClass('glyphicon-unchecked');
        }
    }

    function refreshRowProgress($row, kind) {
        kind = kind || null;
        var $steps = kind
            ? $row.find('.kf-step[data-kind="' + kind + '"]')
            : $row.find('.kf-step');
        var total = $steps.length;
        var clean = $steps.filter('.is-done').length;
        var pct = total ? Math.round(100 * clean / total) : 0;
        var allClean = total > 0 && clean === total;

        if (kind) {
            if (kind === 'tds' || kind === 'coa') {
                $row.find('.kf-btn-ok[data-kind="' + kind + '"]').toggle(allClean);
                $row.find('.kf-btn-vyhrady[data-kind="' + kind + '"]').toggle(!allClean);
            } else {
                $row.find('.kf-btn-ok[data-kind="' + kind + '"]').prop('disabled', !allClean);
            }
            var labelPrefix = kind === 'coa' ? 'COA ' : (kind === 'tds' ? 'TDS ' : '');
            var $lab = $row.find('.kf-progress-label[title="' + (kind === 'coa' ? 'COA' : 'TDS') + '"]');
            if ($lab.length) {
                $lab.text(labelPrefix + clean + '/' + total);
            } else if (!$row.find('.kf-progress-label[title]').length) {
                $row.find('.kf-progress-bar').css('width', pct + '%');
                $row.find('.kf-progress-label').first().text(clean + '/' + total);
            }
        } else {
            $row.find('.kf-progress-bar').css('width', pct + '%');
            $row.find('.kf-progress-label').first().text(clean + '/' + total);
        }
    }

    $(document).on('click', '.kf-step', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var $btn = $(this);
        var $row = $btn.closest('.kf-row');
        var offerId = $btn.data('offer-id');
        var step = $btn.data('step');
        var kind = $btn.data('kind') || $row.data('kind') || 'tds';
        var next = $btn.hasClass('is-done') ? 'pending' : 'ok';

        kfApplyStepMode($btn, next === 'ok' ? 'ok' : '');
        refreshRowProgress($row, kind);

        $.post('includes/ajax_kvalita_checklist.php', {
            id: offerId,
            step: step,
            val: next === 'ok' ? 1 : 0,
            kind: kind
        });
    });

    $(document).on('click', '.kf-btn-ok[disabled]', function(e) {
        e.preventDefault();
        e.stopPropagation();
        if (typeof sysAlert === 'function') {
            sysAlert('Nejdřív odboukej všechny body checklistu.', 'warning');
        }
    });

    $(document).on('click', '.btn-quality-vyhrady', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var $btn = $(this);
        if ($btn.is(':hidden')) return;
        var $row = $btn.closest('.kf-row');
        var pending = collectPendingSteps($row, 'tds');
        try { localStorage.setItem(KF_VIEW_KEY, 'fronta'); } catch (err) {}
        openQualityVyhradyModal($btn.data('id'), $btn.data('status') || 13, pending, 'tds');
    });

    $(document).on('click', '.btn-coa-vyhrady', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var $btn = $(this);
        if ($btn.is(':hidden')) return;
        var $row = $btn.closest('.kf-row');
        var pending = collectPendingSteps($row, 'coa');
        try { localStorage.setItem(KF_VIEW_KEY, 'fronta'); } catch (err) {}
        openQualityVyhradyModal($btn.data('id'), 0, pending, 'coa');
    });

    $(document).on('click', '.btn-coa-approve', function(e) {
        if ($(this).is(':hidden')) {
            e.preventDefault();
            e.stopPropagation();
        }
    });

    // DOPLNIT / KO z fronty
    $(document).on('click', '#kvalita-fronta .btn-prompt-reason', function() {
        try { localStorage.setItem(KF_VIEW_KEY, 'fronta'); } catch (err) {}
    });

    // COA OK — zůstat na Frontě
    $(document).on('click', '.btn-coa-approve:not([disabled])', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var id = $(this).data('id');
        var go = function() {
            $.post('includes/ajax_coa_action.php', { id: id, action: 'approve' }, function(res) {
                if (typeof res === 'string') {
                    try { res = JSON.parse(res); } catch (err) { res = null; }
                }
                if (!res || !res.ok) {
                    if (typeof sysAlert === 'function') {
                        sysAlert((res && res.error) || 'COA OK selhalo.', 'danger');
                    }
                    return;
                }
                try { localStorage.setItem(KF_VIEW_KEY, 'fronta'); } catch (err) {}
                safeReload({ forceBoard: true });
            }).fail(function() {
                if (typeof sysAlert === 'function') sysAlert('Chyba spojení při COA OK.', 'danger');
            });
        };
        if (typeof sysConfirm === 'function') {
            sysConfirm('Potvrdit <b>COA OK</b>?<br><small class="text-muted">Šarže / rozbor je v pořádku — lze pustit k výrobnímu testu.</small>', go, 'Ano, COA OK', 'btn-success');
        } else {
            go();
        }
    });

    // COA DOPLNIT (status beze změny)
    $(document).on('click', '.btn-coa-doplnit', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var id = $(this).data('id');
        try { localStorage.setItem(KF_VIEW_KEY, 'fronta'); } catch (err) {}
        var send = function(note) {
            $.post('includes/ajax_coa_action.php', { id: id, action: 'doplnit', poznamka: note }, function(res) {
                if (typeof res === 'string') {
                    try { res = JSON.parse(res); } catch (err) { res = null; }
                }
                if (!res || !res.ok) {
                    if (typeof sysAlert === 'function') {
                        sysAlert((res && res.error) || 'Doplnění COA selhalo.', 'danger');
                    }
                    return;
                }
                safeReload({ forceBoard: true });
            });
        };
        if (typeof sysPrompt === 'function') {
            sysPrompt('Co má nákup u COA doplnit / opravit?', function(val) {
                var note = (val || '').trim();
                if (!note) {
                    if (typeof sysAlert === 'function') sysAlert('Zadejte důvod.', 'warning');
                    return;
                }
                send(note);
            }, 'Odeslat nákupu', 'btn-warning');
        } else {
            var note = window.prompt('Co má nákup u COA doplnit?');
            if (note === null) return;
            note = String(note).trim();
            if (!note) return;
            send(note);
        }
    });

    // Překlasifikace typu dokumentu — nejdřív potvrzení, pak změna
    var OF_TYPE_LABELS = { spec: 'TDS', lab: 'COA', other: 'Ostatní' };

    $(document).on('change', '.of-type-select', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var $sel = $(this);
        var $panel = $sel.closest('.of-panel');
        var $row = $sel.closest('.of-row');
        var id = $sel.data('id');
        var token = $sel.data('token');
        var from = String($sel.data('current') || '');
        var to = String($sel.val() || '');
        var ctx = $panel.hasClass('of-panel-fronta') ? 'fronta' : 'detail';
        var fname = $sel.closest('.of-file').find('.of-file-name').text() || 'soubor';

        if (!to || to === from) {
            $sel.val(from);
            return;
        }

        // Vrátit select na původní, dokud nepotvrdí
        $sel.val(from);

        var fromL = OF_TYPE_LABELS[from] || from;
        var toL = OF_TYPE_LABELS[to] || to;
        var msg = 'Přesunout <b>' + $('<div>').text(fname).html() + '</b><br>'
            + fromL + ' → <b>' + toL + '</b>?';
        if (from === 'spec' || from === 'lab') {
            msg += '<br><small class="text-muted">Slot „' + fromL + '“ zůstane prázdný — nákup má dodat správný dokument.</small>';
        }

        var doChange = function() {
            $row.addClass('is-busy');
            $.post('includes/ajax_reclassify_file.php', {
                id: id,
                token: token,
                type: to,
                context: ctx
            }).done(function(res) {
                if (typeof res === 'string') {
                    try { res = JSON.parse(res); } catch (err) { res = null; }
                }
                if (!res || !res.ok) {
                    $row.removeClass('is-busy');
                    if (typeof sysAlert === 'function') {
                        sysAlert((res && res.error) || 'Nepodařilo se změnit typ.', 'danger');
                    }
                    return;
                }
                if (res.html) {
                    $panel.replaceWith($(res.html));
                } else {
                    $row.removeClass('is-busy');
                }
                var $kf = $('.kf-row[data-offer-id="' + id + '"]');
                if ($kf.length && res.seznam_souboru !== undefined) {
                    $kf.attr('data-files', res.seznam_souboru);
                }
                if (ctx === 'fronta') {
                    try { localStorage.setItem(KF_VIEW_KEY, 'fronta'); } catch (err) {}
                }
                setTimeout(function() { safeReload({ forceBoard: true }); }, 350);
            }).fail(function() {
                $row.removeClass('is-busy');
                if (typeof sysAlert === 'function') {
                    sysAlert('Chyba spojení při změně typu.', 'danger');
                }
            });
        };

        if (typeof sysConfirm === 'function') {
            sysConfirm(msg, doChange, 'Ano, přesunout', 'btn-warning');
        } else if (window.confirm(fname + ': ' + fromL + ' → ' + toL + '?')) {
            doChange();
        }
    });

}); // KONEC $(document).ready()