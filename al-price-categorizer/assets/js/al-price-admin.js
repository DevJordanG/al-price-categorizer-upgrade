jQuery(function ($) {

    /* ========================================================
       TAB HANDLING (RUN / PREVIEW / ANALYTICS)
       ======================================================== */
    $('.al-nav-tabs .nav-tab').on('click', function (e) {
        e.preventDefault();

        var tab = $(this).data('tab');

        $('.al-nav-tabs .nav-tab').removeClass('nav-tab-active');
        $(this).addClass('nav-tab-active');

        $('.al-tab-panel').hide();
        $('#al-tab-' + tab).show();
    });

    /* ========================================================
       RUN TAB: FULL CATEGORIZATION
       ======================================================== */

    var running = false;

    function updateProgress(total, processed) {
        if (total <= 0) {
            $('#al-price-progress-bar').css('width', '0%');
            $('#al-price-progress-text').text('0%');
            return;
        }

        var percent = Math.min(100, Math.round((processed / total) * 100));
        $('#al-price-progress-bar').css('width', percent + '%');
        $('#al-price-progress-text').text(percent + '% (' + processed + ' / ' + total + ')');
    }

    function runBatch() {
        if (!running) return;

        $.post(
            ALPriceCategorizer.ajax_url,
            {
                action: 'al_price_batch',
                nonce: ALPriceCategorizer.nonce,
                batch_size: ALPriceCategorizer.batch_size
            }
        ).done(function (response) {

            if (!response || !response.success) {
                running = false;
                $('#al-price-result-message').html(
                    '<div class="notice notice-error"><p>Error during batch run.</p></div>'
                );
                $('#al-price-start').prop('disabled', false).text('Run Full Categorization');
                return;
            }

            var data = response.data || {};
            updateProgress(data.total, data.processed);

            if (data.done) {
                running = false;
                $('#al-price-result-message').html(
                    '<div class="notice notice-success"><p>Price categorization completed. Email report sent.</p></div>'
                );
                $('#al-price-start').prop('disabled', false).text('Run Full Categorization');
            } else {
                setTimeout(runBatch, 300);
            }

        }).fail(function () {
            running = false;
            $('#al-price-result-message').html(
                '<div class="notice notice-error"><p>AJAX request failed. Please check console/logs.</p></div>'
            );
            $('#al-price-start').prop('disabled', false).text('Run Full Categorization');
        });
    }

    $('#al-price-start').on('click', function (e) {
        e.preventDefault();
        if (running) return;

        running = true;
        $('#al-price-result-message').empty();
        $('#al-price-progress-container').show();
        updateProgress(0, 0);

        $('#al-price-start').prop('disabled', true).text('Running...');

        $.post(
            ALPriceCategorizer.ajax_url,
            {
                action: 'al_price_start',
                nonce: ALPriceCategorizer.nonce
            }
        ).done(function (response) {

            if (!response || !response.success) {
                running = false;
                $('#al-price-result-message').html(
                    '<div class="notice notice-error"><p>Failed to start run.</p></div>'
                );
                $('#al-price-start').prop('disabled', false).text('Run Full Categorization');
                return;
            }

            var data = response.data || {};
            updateProgress(data.total, data.processed);

            if (data.done) {
                running = false;
                $('#al-price-result-message').html(
                    '<div class="notice notice-success"><p>' + (data.message || 'Nothing to process.') + '</p></div>'
                );
                $('#al-price-start').prop('disabled', false).text('Run Full Categorization');
            } else {
                runBatch();
            }

        }).fail(function () {
            running = false;
            $('#al-price-result-message').html(
                '<div class="notice notice-error"><p>AJAX request failed. Please check console/logs.</p></div>'
            );
            $('#al-price-start').prop('disabled', false).text('Run Full Categorization');
        });
    });

    /* ========================================================
       SNAPSHOT + ROLLBACK
       ======================================================== */

    $('#al-snapshot-create').on('click', function (e) {
        e.preventDefault();

        $('#al-snapshot-message').html('');

        $.post(ALPriceCategorizer.ajax_url, {
            action: 'al_snapshot_create',
            nonce: ALPriceCategorizer.nonce
        }).done(function (res) {

            if (!res || !res.success) {
                $('#al-snapshot-message').html(
                    '<div class="notice notice-error"><p>Snapshot creation failed.</p></div>'
                );
                return;
            }

            $('#al-snapshot-message').html(
                '<div class="notice notice-success"><p>' + res.data.message + '</p></div>'
            );

            // Reload so the snapshot metadata + rollback button state update
            setTimeout(function () {
                window.location.reload();
            }, 1000);

        }).fail(function () {
            $('#al-snapshot-message').html(
                '<div class="notice notice-error"><p>Snapshot creation failed.</p></div>'
            );
        });
    });

    $('#al-snapshot-rollback').on('click', function (e) {
        e.preventDefault();

        if ($(this).is(':disabled')) {
            return;
        }

        if (!window.confirm('Are you sure you want to roll back the last snapshot? This will overwrite price categories for all products in the snapshot.')) {
            return;
        }

        $('#al-snapshot-message').html('');

        $.post(ALPriceCategorizer.ajax_url, {
            action: 'al_snapshot_rollback',
            nonce: ALPriceCategorizer.nonce
        }).done(function (res) {

            if (!res || !res.success) {
                var msg = (res && res.data && res.data.message) ? res.data.message : 'Rollback failed.';
                $('#al-snapshot-message').html(
                    '<div class="notice notice-error"><p>' + msg + '</p></div>'
                );
                return;
            }

            $('#al-snapshot-message').html(
                '<div class="notice notice-success"><p>' + res.data.message + '</p></div>'
            );

            setTimeout(function () {
                window.location.reload();
            }, 1200);

        }).fail(function () {
            $('#al-snapshot-message').html(
                '<div class="notice notice-error"><p>Rollback failed.</p></div>'
            );
        });
    });

    /* ========================================================
       PREVIEW TAB
       ======================================================== */

    $('#al-preview-btn').on('click', function (e) {
        e.preventDefault();

        $('#al-preview-summary').hide();
        $('#al-preview-details').hide();
        $('#al-preview-details-toggle').hide();
        $('#al-preview-details-body').empty();
        $('#al-preview-pagination').empty();

        $.get(ALPriceCategorizer.ajax_url, {
            action: 'al_price_preview_summary',
            nonce: ALPriceCategorizer.nonce
        }).done(function (res) {

            if (!res || !res.success) {
                alert('Failed to load preview summary.');
                return;
            }

            var s = res.data || {};

            $('#al-prev-total').text(s.total_products || 0);
            $('#al-prev-new').text(s.new_products || 0);
            $('#al-prev-changed').text(s.price_changed || 0);
            $('#al-prev-invalid').text(s.invalid_price || 0);
            $('#al-prev-updates').text(s.total_updates || 0);

            $('#al-preview-summary').show();

            if ((s.total_updates || 0) > 0) {
                $('#al-preview-details-toggle').show();
            }

        }).fail(function () {
            alert('Failed to load preview summary.');
        });
    });

    $('#al-preview-details-btn').on('click', function (e) {
        e.preventDefault();
        loadPreviewDetails(1);
    });

    function loadPreviewDetails(page) {
        $.get(ALPriceCategorizer.ajax_url, {
            action: 'al_price_preview_details',
            nonce: ALPriceCategorizer.nonce,
            page: page
        }).done(function (res) {

            if (!res || !res.success) {
                alert('Failed to load detailed changes.');
                return;
            }

            var data = res.data || {};
            var rows = data.rows || [];
            var maxPages = data.max_pages || 1;
            var currentPage = data.page || 1;

            var $body = $('#al-preview-details-body');
            $body.empty();

            rows.forEach(function (row) {
                var oldPrice = (row.old_price === null || row.old_price === undefined) ? '-' : row.old_price;
                var oldBucket = row.old_bucket || '-';

                var tr = '<tr>' +
                    '<td>' + row.id + '</td>' +
                    '<td>' + row.title + '</td>' +
                    '<td>' + oldPrice + '</td>' +
                    '<td>' + row.new_price + '</td>' +
                    '<td>' + oldBucket + '</td>' +
                    '<td>' + (row.new_bucket || '-') + '</td>' +
                    '</tr>';

                $body.append(tr);
            });

            var $pagination = $('#al-preview-pagination');
            $pagination.empty();

            if (maxPages > 1) {
                for (var i = 1; i <= maxPages; i++) {
                    if (i === currentPage) {
                        $pagination.append('<span style="margin-right:5px;"><strong>' + i + '</strong></span>');
                    } else {
                        $pagination.append(
                            '<a href="#" class="al-preview-page" data-page="' + i + '" style="margin-right:5px;">' + i + '</a>'
                        );
                    }
                }

                $('.al-preview-page').on('click', function (e) {
                    e.preventDefault();
                    var p = parseInt($(this).data('page'), 10) || 1;
                    loadPreviewDetails(p);
                });
            }

            $('#al-preview-details').show();

        }).fail(function () {
            alert('Failed to load detailed changes.');
        });
    }

    /* ========================================================
       ANALYTICS TAB
       ======================================================== */

    function loadAnalytics() {
        $('#al-analytics-loading').show();
        $('#al-analytics-content').hide();

        $.get(ALPriceCategorizer.ajax_url, {
            action: 'al_price_analytics',
            nonce: ALPriceCategorizer.nonce
        }).done(function (res) {

            if (!res || !res.success) {
                $('#al-analytics-loading').text('Failed to load analytics.');
                return;
            }

            var data = res.data || {};
            var buckets = data.buckets || [];

            $('#al-analytics-total').text(data.total_products || 0);
            $('#al-analytics-invalid').text(data.invalid_price || 0);

            var $body = $('#al-analytics-buckets-body');
            $body.empty();

            var labels = [];
            var counts = [];

            buckets.forEach(function (b) {
                labels.push(b.label);
                counts.push(b.count);

                var tr = '<tr>' +
                    '<td>' + b.label + '</td>' +
                    '<td>' + b.count + '</td>' +
                    '<td>' + b.avg_price + '</td>' +
                    '<td>' + b.min_price + '</td>' +
                    '<td>' + b.max_price + '</td>' +
                    '</tr>';

                $body.append(tr);
            });

            var ctx = document.getElementById('al-analytics-chart');
            if (ctx) {
                new Chart(ctx, {
                    type: 'bar',
                    data: {
                        labels: labels,
                        datasets: [{
                            label: 'Products per bucket',
                            data: counts
                        }]
                    },
                    options: {
                        responsive: true,
                        plugins: {
                            legend: {
                                display: false
                            }
                        },
                        scales: {
                            x: {
                                ticks: {
                                    autoSkip: false
                                }
                            }
                        }
                    }
                });
            }

            $('#al-analytics-loading').hide();
            $('#al-analytics-content').show();

        }).fail(function () {
            $('#al-analytics-loading').text('Failed to load analytics.');
        });
    }

    // Auto-load analytics when that tab is opened
    $('.al-nav-tabs .nav-tab[data-tab="analytics"]').on('click', function () {
        loadAnalytics();
    });

    // Check fail-safe state on page load
    function checkFailSafe() {
        $.post(ALPriceCategorizer.ajax_url, {
            action: 'al_price_state',
            nonce: ALPriceCategorizer.nonce
        }, function(res) {
            if (res.success && res.data.status === 'RUNNING') {
                $('#al-snapshot-warning').show();
            }
        });
    }

    checkFailSafe();

    // Rollback action
    $('#al-rollback-btn').on('click', function(){
        if (!confirm('Are you sure you want to rollback the last snapshot?')) return;

        $.post(ALPriceCategorizer.ajax_url, {
            action: 'al_price_rollback',
            nonce: ALPriceCategorizer.nonce
        }, function(res){
            if (res.success) {
                $('#al-rollback-result').html(
                    '<div class="updated"><p>Rollback complete. Restored ' +
                    res.data.restored + ' products.</p></div>'
                );
            } else {
                $('#al-rollback-result').html(
                    '<div class="error"><p>' + res.data.message + '</p></div>'
                );
            }
        });
    });

});
