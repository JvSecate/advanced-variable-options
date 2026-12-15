jQuery(function ($) {
  const settings = window.avoIdentifiers || {};

  // Publication status of a product row, after a save or a visibility change.
  const updateRowStatus = (id, status, label, cssClass) => {
    const row = $('.avo-stock-row[data-product-id="' + id + '"]');
    row.find('.avo-stock-row__status .avo-stock-publication').attr('class', 'avo-stock-publication ' + cssClass).text(label);
    row.find('.avo-stock-row__meta').first().text('#' + id + (status === 'publish' ? '' : ' \u00b7 ' + label));
    row.find('.avo-stock-visibility-one')
      .attr('data-target', status === 'publish' ? 'private' : 'publish')
      .text(status === 'publish' ? settings.makePrivate : settings.makePublic);
  };

  // Inline SKU / EAN editing.
  $(document).on('change', '.avo-identifier__input', function () {
    const input = $(this);
    const status = input.siblings('.avo-identifier__status');
    const value = $.trim(input.val());
    input.val(value);
    if (value === input.attr('data-original')) {
      return;
    }

    input.prop('disabled', true).removeClass('is-invalid');
    status.removeClass('is-error').text(settings.saving);
    $.post(settings.ajaxUrl, {
      action: 'avo_save_identifier',
      nonce: settings.nonce,
      product_id: input.attr('data-product-id'),
      field: input.attr('data-field'),
      value,
    })
      .done((response) => {
        if (!response?.success) {
          throw response;
        }
        input.attr('data-original', value).toggleClass('is-missing', value === '');
        status.text(settings.saved);
        window.setTimeout(() => status.text(''), 2500);
        updateRowStatus(response.data.parentId, response.data.status, response.data.statusLabel, response.data.statusClass);
        // Loaded variation fields hold the old value and would overwrite it on the next product update.
        $('#variable_product_options').trigger('reload');
      })
      .fail((xhr) => {
        input.addClass('is-invalid');
        status.addClass('is-error').text(xhr?.responseJSON?.data?.message || settings.error);
      })
      .always(() => input.prop('disabled', false));
  });

  const page = $('.avo-stock-page');
  if (!page.length) {
    return;
  }

  // Variation rows.
  page.on('click', '.avo-stock-expand', function () {
    const button = $(this);
    const row = button.closest('.avo-stock-row');
    const open = button.attr('aria-expanded') !== 'true';
    button.attr('aria-expanded', open ? 'true' : 'false');
    page.find('.avo-stock-variation[data-parent-id="' + row.attr('data-product-id') + '"]').prop('hidden', !open);
    button.text(open ? button.attr('data-hide') : button.attr('data-show'));
  });

  // Selection and deletion.
  const checks = () => page.find('.avo-stock-check');
  const syncSelection = () => {
    const picked = checks().filter(':checked').length;
    page.find('.avo-stock-delete-selected, .avo-stock-visibility-selected').prop('disabled', picked === 0);
    page.find('.avo-stock-delete-count').text(picked ? settings.selected.replace('%d', picked) : '');
    page.find('.avo-stock-check-all').prop({
      checked: picked > 0 && picked === checks().length,
      indeterminate: picked > 0 && picked < checks().length,
    });
  };

  page.on('change', '.avo-stock-check', syncSelection);
  page.on('change', '.avo-stock-check-all', function () {
    checks().prop('checked', $(this).prop('checked'));
    syncSelection();
  });

  const trash = (ids, message) => {
    if (!ids.length) {
      window.alert(settings.noSelection);
      return;
    }
    if (!window.confirm(message)) {
      return;
    }
    page.find('button').prop('disabled', true);
    $.post(settings.ajaxUrl, { action: 'avo_trash_products', nonce: settings.nonce, product_ids: ids })
      .done((response) => {
        if (!response?.success) {
          throw response;
        }
        response.data.trashed.forEach((id) => {
          page.find('.avo-stock-row[data-product-id="' + id + '"], .avo-stock-variation[data-parent-id="' + id + '"]').remove();
        });
        page.find('.avo-stock-delete-count').text(response.data.message);
      })
      .fail((xhr) => window.alert(xhr?.responseJSON?.data?.message || settings.error))
      .always(() => {
        page.find('button').prop('disabled', false);
        syncSelection();
      });
  };

  page.on('click', '.avo-stock-delete-selected', () => {
    trash(checks().filter(':checked').map((_i, el) => $(el).val()).get(), settings.confirmDelete);
  });
  page.on('click', '.avo-stock-delete-one', function () {
    trash([$(this).attr('data-product-id')], settings.confirmOne);
  });

  const notice = page.find('.avo-stock-page__notice');
  const setVisibility = (ids, target, message) => {
    if (!ids.length) {
      window.alert(settings.noSelection);
      return;
    }
    if (target === 'private' && !window.confirm(message)) {
      return;
    }
    const buttons = page.find('button');
    buttons.prop('disabled', true);
    notice.prop('hidden', true).empty();
    $.post(settings.ajaxUrl, { action: 'avo_set_products_visibility', nonce: settings.nonce, product_ids: ids, target })
      .done((response) => {
        if (!response?.success) {
          throw response;
        }
        const failed = [];
        response.data.results.forEach((result) => {
          updateRowStatus(result.id, result.status, result.statusLabel, result.statusClass);
          if (!result.ok) {
            failed.push(result.message);
          }
        });
        page.find('.avo-stock-delete-count').text(response.data.message);
        if (failed.length) {
          notice.append($('<p />').append($('<strong />').text(settings.notUpdated)));
          const list = $('<ul />').appendTo(notice);
          failed.forEach((text) => $('<li />').text(text).appendTo(list));
          notice.prop('hidden', false);
        }
      })
      .fail((xhr) => window.alert(xhr?.responseJSON?.data?.message || settings.error))
      .always(() => {
        buttons.prop('disabled', false);
        syncSelection();
      });
  };

  page.on('click', '.avo-stock-visibility-selected', function () {
    setVisibility(checks().filter(':checked').map((_i, el) => $(el).val()).get(), $(this).attr('data-target'), settings.confirmPrivate);
  });
  page.on('click', '.avo-stock-visibility-one', function () {
    setVisibility([$(this).attr('data-product-id')], $(this).attr('data-target'), settings.confirmPrivateOne);
  });

  syncSelection();
});
