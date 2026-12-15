// ListingLab front end (jQuery + Bootstrap 5).
// The dashboard never waits for the AI: it uploads, then polls status.php every 3 seconds while anything is
// in flight (every 10 seconds when idle), so you can watch PENDING -> PROCESSING -> COMPLETED happen live.
(function ($) {
    'use strict';

    // ---------- Every page ----------

    // Show/hide password: any button with data-toggle-password="ID" switches that input.
    $(document).on('click', '[data-toggle-password]', function () {
        var input = document.getElementById(this.getAttribute('data-toggle-password'));
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        this.textContent = show ? 'Hide' : 'Show';
    });

    // QR code on setup_2fa.php (kept out of the page itself so the Content-Security-Policy can block inline scripts).
    var qr = document.getElementById('qrcode');
    if (qr && qr.getAttribute('data-otpauth') && window.QRCode) {
        new window.QRCode(qr, { text: qr.getAttribute('data-otpauth'), width: 200, height: 200 });
    }

    var $dash = $('#dashboard');
    if (!$dash.length) {
        return;
    }

    // ---------- Dashboard ----------

    var csrf = $('meta[name="csrf-token"]').attr('content');
    var maxBytes = parseInt($dash.attr('data-max-bytes'), 10) || 15728640;
    var pollTimer = null;
    var lastRowsHtml = '';
    var current = null;   // the asset open in the pop-up

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function badge(status) {
        var style = { PENDING: 'secondary', PROCESSING: 'primary', RETRYING: 'warning', COMPLETED: 'success', FAILED: 'danger' }[status] || 'secondary';
        var spinner = (status === 'PROCESSING') ? '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>' : '';
        return '<span class="badge text-bg-' + style + '">' + spinner + esc(status) + '</span>';
    }

    function money(price) {
        if (!price || price.low == null) {
            return '';
        }
        var low = '$' + Math.round(price.low);
        return (price.high != null && Math.round(price.high) !== Math.round(price.low)) ? low + '-$' + Math.round(price.high) : low;
    }

    function fileExt(name) {
        var parts = String(name).split('.');
        return parts.length > 1 ? parts.pop().toUpperCase().slice(0, 4) : 'FILE';
    }

    function thumb(a) {
        if (a.is_image) {
            return '<img class="ll-thumb rounded" src="file.php?id=' + encodeURIComponent(a.id) + '" alt="" loading="lazy">';
        }
        return '<span class="ll-thumb ll-thumb-ext rounded">' + esc(fileExt(a.filename)) + '</span>';
    }

    function alertBox($target, type, message) {
        $target.html('<div class="alert alert-' + type + ' py-2 small mb-3" role="alert">' + esc(message) + '</div>');
    }

    // ----- Table + live status -----

    function renderRows(assets) {
        var html;
        if (!assets.length) {
            html = '<tr><td colspan="5" class="text-center text-muted py-5">No uploads yet. Drop a product photo on the left to make your first listing.</td></tr>';
        } else {
            html = assets.map(function (a) {
                var note = '';
                if (a.status === 'RETRYING' || a.status === 'FAILED') {
                    note = '<div class="small text-' + (a.status === 'FAILED' ? 'danger' : 'warning-emphasis') + ' ll-error">' + esc(a.error || '') + '</div>';
                }
                if (a.attempts > 1 && a.status !== 'FAILED') {
                    note += '<div class="small text-muted">try ' + a.attempts + '</div>';
                }
                var listing = a.title
                    ? '<div class="fw-semibold ll-title">' + esc(a.title) + '</div><div class="small text-muted">' + esc(a.category || '') + (a.price ? ' · ' + money(a.price) : '') + '</div>'
                    : '<span class="text-muted small">' + (a.status === 'FAILED' ? '-' : 'Waiting for the AI…') + '</span>';
                return '<tr class="ll-row" data-id="' + esc(a.id) + '" tabindex="0">'
                    + '<td class="ll-thumb-cell">' + thumb(a) + '</td>'
                    + '<td class="ll-file"><div class="text-break small fw-semibold">' + esc(a.filename) + '</div><div class="small text-muted">' + esc(a.size) + ' · ' + esc(a.created_at) + '</div></td>'
                    + '<td class="small">' + esc(a.service) + '<div class="text-muted">' + esc(a.marketplace) + '</div></td>'
                    + '<td>' + badge(a.status) + note + '</td>'
                    + '<td>' + listing + '</td>'
                    + '</tr>';
            }).join('');
        }
        if (html !== lastRowsHtml) {   // only touch the page when something changed (no flicker)
            $('#assetRows').html(html);
            lastRowsHtml = html;
        }
    }

    function poll() {
        clearTimeout(pollTimer);
        $.getJSON('status.php').done(function (data) {
            renderRows(data.assets);
            $.each(data.counts, function (status, n) {
                $('[data-count="' + status + '"]').text(n);
            });
            $('#usageUsed').text(data.usage.used);
            $('#usageBar').css('width', Math.min(100, Math.round(data.usage.used / Math.max(1, data.usage.limit) * 100)) + '%');
            $('#liveIndicator').text(data.active ? 'Live · AI working' : 'Live');
            pollTimer = setTimeout(poll, data.active ? 3000 : 10000);
        }).fail(function (xhr) {
            if (xhr.status === 401) {
                window.location = 'index.php';
                return;
            }
            $('#liveIndicator').text('Reconnecting…');
            pollTimer = setTimeout(poll, 10000);
        });
    }

    // ----- Upload -----

    var $file = $('#fileInput');
    var $alert = $('#uploadAlert');

    $file.on('change', function () {
        var f = this.files[0];
        $('#fileName').text(f ? f.name + ' (' + Math.max(1, Math.round(f.size / 1024)) + ' KB)' : 'Photo, PDF spec sheet, voice note or short video');
        if (f) {
            $alert.empty();   // a new file was picked; clear the last message
        }
        if (f && f.size > maxBytes) {
            alertBox($alert, 'warning', 'That file is bigger than ' + Math.round(maxBytes / 1048576) + ' MB.');
        }
    });

    $('#dropZone').on('dragover dragenter', function (e) {
        e.preventDefault();
        $(this).addClass('ll-drop-active');
    }).on('dragleave drop', function (e) {
        e.preventDefault();
        $(this).removeClass('ll-drop-active');
    }).on('drop', function (e) {
        var files = e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.files;
        if (files && files.length) {
            $file[0].files = files;
            $file.trigger('change');
        }
    });

    $('#uploadForm').on('submit', function (e) {
        e.preventDefault();
        var f = $file[0].files[0];
        if (!f) {
            alertBox($alert, 'warning', 'Choose a file first.');
            return;
        }
        var data = new FormData();
        data.append('file', f);
        data.append('marketplace', $('#marketplace').val());

        var $bar = $('#uploadProgress').removeClass('d-none').find('.progress-bar').css('width', '0%');
        var $button = $('#uploadButton').prop('disabled', true).text('Uploading…');

        $.ajax({
            url: 'upload.php',
            type: 'POST',
            data: data,
            processData: false,
            contentType: false,
            dataType: 'json',
            headers: { 'X-CSRF-Token': csrf },
            xhr: function () {
                var xhr = $.ajaxSettings.xhr();
                if (xhr.upload) {
                    xhr.upload.addEventListener('progress', function (ev) {
                        if (ev.lengthComputable) {
                            $bar.css('width', Math.round(ev.loaded / ev.total * 100) + '%');
                        }
                    });
                }
                return xhr;
            }
        }).done(function (res) {
            alertBox($alert, 'success', res.message + ' Watch its status on the right.');
            $('#uploadForm')[0].reset();
            $file.trigger('change');
        }).fail(function (xhr) {
            var msg = (xhr.responseJSON && xhr.responseJSON.error) || 'Upload failed (HTTP ' + xhr.status + ').';
            alertBox($alert, xhr.status === 415 || xhr.status === 413 ? 'warning' : 'danger', msg);
        }).always(function () {
            $button.prop('disabled', false).text('Upload and generate listing');
            setTimeout(function () { $('#uploadProgress').addClass('d-none'); }, 600);
            poll();
        });
    });

    // ----- Details pop-up -----

    function listItems(items) {
        return '<ul class="mb-0">' + items.map(function (i) { return '<li>' + esc(i) + '</li>'; }).join('') + '</ul>';
    }

    function renderAsset(a) {
        var m = a.metadata || {};
        var html = '';
        if (a.file_url) {
            if (/^image\//.test(a.mime_type)) {
                html += '<img class="img-fluid rounded mb-3 ll-preview" src="' + esc(a.file_url) + '" alt="Uploaded photo">';
            } else if (/^audio\//.test(a.mime_type)) {
                html += '<audio class="w-100 mb-3" controls src="' + esc(a.file_url) + '"></audio>';
            } else if (/^video\//.test(a.mime_type)) {
                html += '<video class="w-100 rounded mb-3" controls src="' + esc(a.file_url) + '"></video>';
            } else {
                html += '<p><a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="' + esc(a.file_url) + '">Open the PDF</a></p>';
            }
        }
        html += '<div class="d-flex flex-wrap gap-2 align-items-center mb-2">' + badge(a.status)
            + '<span class="small text-muted">' + esc(a.service) + ' · ' + esc(a.marketplace) + ' · ' + esc(a.size) + '</span></div>';
        if (a.error) {
            html += '<div class="alert alert-' + (a.status === 'FAILED' ? 'danger' : 'warning') + ' py-2 small">' + esc(a.error) + '</div>';
        }
        if (a.status !== 'COMPLETED') {
            html += '<p class="text-muted small">The listing appears here when the AI worker finishes.</p>';
            return html;
        }

        html += '<h3 class="h4 mt-2">' + esc(a.title) + '</h3>';
        html += '<p class="mb-2"><span class="fs-5 fw-semibold">' + esc(money(a.price)) + '</span> '
            + '<span class="text-muted">' + esc(a.category || '') + (m.condition && m.condition !== 'unknown' ? ' · ' + esc(m.condition) : '') + '</span></p>';
        if (a.tags && a.tags.length) {
            html += '<p>' + a.tags.map(function (t) { return '<span class="badge rounded-pill text-bg-light border me-1">' + esc(t) + '</span>'; }).join('') + '</p>';
        }
        if (a.summary) {
            html += '<p class="lead fs-6">' + esc(a.summary) + '</p>';
        }
        if (m.description) {
            html += '<h4 class="h6">Description</h4><p class="ll-pre">' + esc(m.description) + '</p>';
        }
        if (m.key_features && m.key_features.length) {
            html += '<h4 class="h6">Key features</h4>' + listItems(m.key_features);
        }
        var specs = m.specs && typeof m.specs === 'object' ? Object.keys(m.specs) : [];
        if (specs.length) {
            html += '<h4 class="h6 mt-3">Specs</h4><table class="table table-sm small"><tbody>'
                + specs.map(function (k) { return '<tr><th class="w-50">' + esc(k) + '</th><td>' + esc(m.specs[k]) + '</td></tr>'; }).join('')
                + '</tbody></table>';
        }
        if (m.colors && m.colors.length) {
            html += '<p class="small mb-1"><strong>Colors:</strong> ' + esc(m.colors.join(', ')) + '</p>';
        }
        if (m.materials && m.materials.length) {
            html += '<p class="small mb-1"><strong>Materials:</strong> ' + esc(m.materials.join(', ')) + '</p>';
        }
        if (m.transcript) {
            html += '<details class="mt-3"><summary class="fw-semibold">Transcript</summary><p class="ll-pre small mt-2">' + esc(m.transcript) + '</p></details>';
        }
        if (m.content_warnings && m.content_warnings.length) {
            html += '<div class="alert alert-warning small mt-3"><strong>Heads up:</strong>' + listItems(m.content_warnings) + '</div>';
        }
        html += '<details class="mt-3"><summary class="small text-muted">AI JSON saved in Cloud SQL (extracted_metadata)</summary>'
            + '<pre class="small bg-body-tertiary p-2 rounded mt-2">' + esc(JSON.stringify(m, null, 2)) + '</pre></details>';
        html += '<p class="small text-muted mt-3 mb-0">Model: ' + esc(a.ai_model || '') + ' · finished ' + esc(a.completed || '') + '</p>';
        return html;
    }

    function openAsset(id) {
        $.getJSON('asset.php', { id: id }).done(function (res) {
            current = res.asset;
            $('#assetModalTitle').text(current.filename);
            $('#assetModalBody').html(renderAsset(current));
            $('#copyListing').toggle(current.status === 'COMPLETED').text('Copy listing text');
            $('#findSimilar').toggle(!!current.can_similar);
            $('#deleteAsset').text('Delete').removeClass('btn-danger').addClass('btn-outline-danger').data('armed', false);
            window.bootstrap.Modal.getOrCreateInstance(document.getElementById('assetModal')).show();
        }).fail(function () {
            poll();
        });
    }

    $('#assetRows').on('click', '.ll-row', function () {
        openAsset($(this).attr('data-id'));
    }).on('keydown', '.ll-row', function (e) {
        if (e.key === 'Enter') {
            openAsset($(this).attr('data-id'));
        }
    });

    $('#copyListing').on('click', function () {
        if (!current) {
            return;
        }
        var m = current.metadata || {};
        var text = [current.title, '', m.description || current.summary || '', '',
            (m.key_features || []).map(function (f) { return '- ' + f; }).join('\n'), '',
            'Tags: ' + (current.tags || []).join(', ')].join('\n').replace(/\n{3,}/g, '\n\n');
        var $btn = $(this);
        navigator.clipboard.writeText(text).then(function () { $btn.text('Copied!'); }, function () { $btn.text('Copy failed'); });
    });

    // Two clicks to delete, instead of a browser pop-up.
    $('#deleteAsset').on('click', function () {
        var $btn = $(this);
        if (!current) {
            return;
        }
        if (!$btn.data('armed')) {
            $btn.data('armed', true).text('Click again to delete').removeClass('btn-outline-danger').addClass('btn-danger');
            return;
        }
        $.ajax({ url: 'asset.php', type: 'POST', data: { action: 'delete', id: current.id }, headers: { 'X-CSRF-Token': csrf } })
            .always(function () {
                window.bootstrap.Modal.getInstance(document.getElementById('assetModal')).hide();
                poll();
            });
    });

    // ----- Search -----

    function resultList(items, emptyText) {
        if (!items.length) {
            return '<p class="small text-muted mb-3">' + esc(emptyText) + '</p>';
        }
        return '<div class="list-group mb-3">' + items.map(function (a) {
            return '<button type="button" class="list-group-item list-group-item-action d-flex gap-3 align-items-center ll-result" data-id="' + esc(a.id) + '">'
                + thumb(a)
                + '<span class="flex-grow-1 text-start"><span class="d-block fw-semibold">' + esc(a.title || a.filename) + '</span>'
                + '<span class="small text-muted">' + esc(a.category || a.service) + (a.price ? ' · ' + money(a.price) : '') + '</span></span>'
                + '<span class="badge text-bg-light border">' + Math.round((a.score || 0) * 100) + '% match</span></button>';
        }).join('') + '</div>';
    }

    $('#searchForm').on('submit', function (e) {
        e.preventDefault();
        var q = $.trim($('#searchInput').val());
        var $out = $('#searchResults').removeClass('d-none');
        if (!q) {
            $out.addClass('d-none').empty();
            return;
        }
        $out.html('<p class="small text-muted mb-0">Searching…</p>');
        $.getJSON('search.php', { q: q }).done(function (res) {
            $out.html(
                '<div class="d-flex justify-content-between align-items-center mb-2"><h3 class="h6 mb-0">Matches by meaning</h3>'
                + '<button type="button" class="btn-close small" aria-label="Close search" id="closeSearch"></button></div>'
                + resultList(res.text, 'No listings match that yet.')
                + '<h3 class="h6">Visual matches <span class="small fw-normal text-muted">(your words compared to the photos themselves)</span></h3>'
                + resultList(res.visual, 'No photos match that yet.')
            );
        }).fail(function (xhr) {
            $out.html('<div class="alert alert-warning small mb-0">' + esc((xhr.responseJSON && xhr.responseJSON.error) || 'Search failed.') + '</div>');
        });
    });

    $('#findSimilar').on('click', function () {
        if (!current) {
            return;
        }
        var name = current.title || current.filename;
        window.bootstrap.Modal.getInstance(document.getElementById('assetModal')).hide();
        var $out = $('#searchResults').removeClass('d-none').html('<p class="small text-muted mb-0">Looking for similar items…</p>');
        $.getJSON('search.php', { similar: current.id }).done(function (res) {
            $out.html('<div class="d-flex justify-content-between align-items-center mb-2"><h3 class="h6 mb-0">Similar to "' + esc(name) + '"</h3>'
                + '<button type="button" class="btn-close small" aria-label="Close search" id="closeSearch"></button></div>'
                + resultList(res.similar, 'Nothing similar yet. Upload a few more items.'));
            $out[0].scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    });

    $('#searchResults').on('click', '.ll-result', function () {
        openAsset($(this).attr('data-id'));
    }).on('click', '#closeSearch', function () {
        $('#searchResults').addClass('d-none').empty();
        $('#searchInput').val('');
    });

    poll();
})(jQuery);
