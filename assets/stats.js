/* Κάρτες στατιστικών: widgets στον πίνακα ελέγχου του WordPress και Επισκόπηση του plugin. */
(function ($) {
    'use strict';

    var config = window.clarifioStats;
    var view = config.view;
    var period = config.period;
    var request = null;

    function visibleCards() {
        return $('[data-clarifio-kpi]').filter(function () {
            // Το WordPress κρύβει με κλάση ή inline στυλ ό,τι είναι κλειστό στις Επιλογές οθόνης
            return !$(this).closest('.postbox').is('.hide-if-js, :hidden');
        });
    }

    function sparkline(values) {
        if (!values || values.length < 2) return '';
        var width = 110, height = 36, pad = 3;
        var min = Math.min.apply(null, values), range = Math.max.apply(null, values) - min || 1;
        var step = (width - pad * 2) / (values.length - 1);
        var points = values.map(function (value, i) {
            return [(pad + i * step).toFixed(1), (height - pad - ((value - min) / range) * (height - pad * 2)).toFixed(1)];
        });
        var line = points.map(function (p, i) { return (i ? 'L' : 'M') + p[0] + ',' + p[1]; }).join(' ');
        var last = points[points.length - 1];
        return '<svg width="' + width + '" height="' + height + '" viewBox="0 0 ' + width + ' ' + height + '" focusable="false">' +
            '<path d="' + line + ' L' + last[0] + ',' + height + ' L' + points[0][0] + ',' + height + ' Z" fill="currentColor" opacity=".12"/>' +
            '<path d="' + line + '" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>' +
            '<circle cx="' + last[0] + '" cy="' + last[1] + '" r="2.5" fill="currentColor"/></svg>';
    }

    function render() {
        $('[data-clarifio-period]').each(function () {
            this.setAttribute('aria-pressed', this.dataset.clarifioPeriod === period ? 'true' : 'false');
        });
        if (!view) return;

        $('[data-clarifio-kpi]').each(function () {
            var $card = $(this), data = view[period] && view[period][this.dataset.clarifioKpi];
            if (!data) return;
            $card.attr('aria-busy', 'false').find('.clarifio-kpi__body').prop('hidden', false);
            $card.find('.clarifio-kpi__message').prop('hidden', true);
            $card.find('.clarifio-kpi__value').text(data.value).attr('data-tone', data.tone);
            $card.find('.clarifio-kpi__spark').html(sparkline(data.trend));
            var $compare = $card.find('.clarifio-kpi__compare').empty();
            if (data.change) $compare.append($('<strong>').text(data.change).attr('data-tone', data.changeTone), ' ');
            $compare.append(document.createTextNode(data.compare));
        });
    }

    function renderError(error) {
        $('[data-clarifio-kpi]').each(function () {
            var $card = $(this).attr('aria-busy', 'false');
            $card.find('.clarifio-kpi__body').prop('hidden', true);
            var $message = $card.find('.clarifio-kpi__message').prop('hidden', false).text((error && error.message) || config.error).append(' ');
            if (error && error.link) $('<a target="_blank" rel="noopener">').attr('href', error.link.url).text(error.link.label).appendTo($message);
            else $('<button type="button" class="button-link">').text(config.retry).on('click', load).appendTo($message);
        });
    }

    // Μία κλήση για όλες τις κάρτες, και μόνο αν υπάρχει ανοιχτή
    function load() {
        if (view || request || !visibleCards().length) return;
        $('[data-clarifio-kpi]').attr('aria-busy', 'true').find('.clarifio-kpi__body').prop('hidden', false).end().find('.clarifio-kpi__message').prop('hidden', true);
        request = $.post(config.ajaxUrl, { action: 'clarifio_get_stats', security: config.nonce })
            .done(function (response) {
                if (response && response.success) { view = response.data; render(); } else renderError(response && response.data);
            })
            .fail(function (xhr) { renderError(xhr.responseJSON && xhr.responseJSON.data); })
            .always(function () { request = null; });
    }

    $(document).on('click', '[data-clarifio-period]', function () {
        if (this.dataset.clarifioPeriod === period) return;
        period = this.dataset.clarifioPeriod;
        render();
        $.post(config.ajaxUrl, { action: 'clarifio_save_stats_period', security: config.nonce, period: period });
    });
    // Άνοιγμα widget από τις Επιλογές οθόνης, ή ξεδίπλωμα κλειστού
    $(document).on('postbox-toggled postbox-columnchange', load);
    $(document).on('click', '.hide-postbox-tog', function () { setTimeout(load, 0); });

    $(function () { render(); load(); });
})(jQuery);
