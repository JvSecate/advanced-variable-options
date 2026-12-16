jQuery(function ($) {
  const settings = window.avoIdentifiers || {};

  // Publication status of a product row, after a save or a visibility change.
  const updateRowStatus = (id, status, label, cssClass) => {
    const row = $('.avo-stock-row[data-product-id="' + id + '"]');
    row.find('.avo-stock-row__status .avo-stock-publication').attr('class', 'avo-stock-publication ' + cssClass).text(label);
    row.find('.avo-stock-row__meta').first().text('#' + id + (status === 'publish' ? '' : ' · ' + label));
    row.find('.avo-stock-visibility-one')
      .attr('data-target', status === 'publish' ? 'private' : 'publish')
      .text(status === 'publish' ? settings.makePrivate : settings.makePublic);
  };

  // Enter saves an inline field. On the product screen it must not submit the product form.
  $(document).on('keydown', '.avo-identifier__input, .avo-price__input, .avo-price-all input[type="text"]', function (event) {
    if (event.key !== 'Enter') {
      return;
    }
    event.preventDefault();
    const box = $(this).closest('.avo-price-all');
    if (box.length) {
      box.find('.avo-price-all__apply').trigger('click');
    } else {
      $(this).trigger('change').trigger('blur');
    }
  });

  // Prices: show what was stored, the product's price range and its status.
  const showPrices = (data) => {
    $.each(data.items, (id, item) => {
      $.each(item, (field, value) => {
        $('.avo-price__input[data-product-id="' + id + '"][data-field="' + field + '"]')
          .val(value).attr('data-original', value).removeClass('is-invalid');
      });
    });
    $('.avo-stock-row[data-product-id="' + data.parentId + '"] .avo-stock-price-range').text(data.range);
    updateRowStatus(data.parentId, data.status, data.statusLabel, data.statusClass);
    // Loaded variation fields hold the old prices and would overwrite them on the next product update.
    $('#variable_product_options').trigger('reload');
  };

  $(document).on('change', '.avo-price__input', function () {
    const input = $(this);
    const status = input.closest('.avo-prices').find('.avo-price__status');
    const value = $.trim(input.val());
    input.val(value);
    if (value === input.attr('data-original')) {
      return;
    }

    input.prop('disabled', true).removeClass('is-invalid');
    status.removeClass('is-error').text(settings.saving);
    $.post(settings.ajaxUrl, {
      action: 'avo_save_price',
      nonce: settings.nonce,
      product_id: input.attr('data-product-id'),
      field: input.attr('data-field'),
      value,
    })
      .done((response) => {
        if (!response?.success) {
          status.addClass('is-error').text(response?.data?.message || settings.error);
          return;
        }
        showPrices(response.data);
        status.text(settings.saved);
        window.setTimeout(() => status.text(''), 2500);
      })
      .fail((xhr) => {
        input.addClass('is-invalid');
        status.addClass('is-error').text(xhr?.responseJSON?.data?.message || settings.error);
      })
      .always(() => input.prop('disabled', false));
  });

  $(document).on('click', '.avo-price-all__apply', function () {
    const button = $(this);
    const box = button.closest('.avo-price-all');
    const status = box.find('.avo-price-all__status');
    const regular = $.trim(box.find('.avo-price-all__regular').val());
    const sale = $.trim(box.find('.avo-price-all__sale').val());
    const removeSale = box.find('.avo-price-all__remove').prop('checked');
    if ((regular || sale || removeSale) && !window.confirm(settings.confirmAllPrices)) {
      return;
    }

    button.prop('disabled', true);
    status.removeClass('is-error').text(settings.saving);
    $.post(settings.ajaxUrl, {
      action: 'avo_set_all_prices',
      nonce: settings.nonce,
      product_id: box.attr('data-product-id'),
      regular,
      sale,
      remove_sale: removeSale ? 1 : 0,
    })
      .done((response) => {
        if (!response?.success) {
          status.addClass('is-error').text(response?.data?.message || settings.error);
          return;
        }
        showPrices(response.data);
        box.find('input[type="text"]').val('');
        box.find('.avo-price-all__remove').prop('checked', false);
        status.text(response.data.message);
      })
      .fail((xhr) => status.addClass('is-error').text(xhr?.responseJSON?.data?.message || settings.error))
      .always(() => button.prop('disabled', false));
  });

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

  const notice = page.find('.avo-stock-page__notice');
  const productChecks = () => page.find('.avo-stock-check');
  const variationChecks = () => page.find('.avo-stock-check-variation');
  const variationRows = (parentId) => page.find('.avo-stock-variation[data-variation-id][data-parent-id="' + parentId + '"]');

  // Variation rows.
  page.on('click', '.avo-stock-expand', function () {
    const button = $(this);
    const id = button.closest('.avo-stock-row').attr('data-product-id');
    const open = button.attr('aria-expanded') !== 'true';
    button.attr('aria-expanded', open ? 'true' : 'false');
    page.find('.avo-stock-variation[data-parent-id="' + id + '"]').prop('hidden', !open);
    button.text(open ? button.attr('data-hide') : button.attr('data-show'));
  });

  // Selection.
  const syncOptions = (parentId) => {
    const rows = variationRows(parentId);
    const optionRow = page.find('.avo-stock-options[data-parent-id="' + parentId + '"]');
    const boxes = rows.find('.avo-stock-check-variation');
    const on = boxes.filter(':checked').length;
    optionRow.find('.avo-stock-parent-all').prop({ checked: boxes.length > 0 && on === boxes.length, indeterminate: on > 0 && on < boxes.length });
    optionRow.find('.avo-stock-option').each(function () {
      const token = $(this).attr('data-token');
      const matching = rows.filter((_i, row) => ($(row).data('tokens') || []).includes(token)).find('.avo-stock-check-variation');
      const checked = matching.filter(':checked').length;
      $(this).prop({ checked: matching.length > 0 && checked === matching.length, indeterminate: checked > 0 && checked < matching.length });
    });
  };

  const syncSelection = () => {
    const products = productChecks().filter(':checked').length;
    const total = products + variationChecks().filter(':checked').length;
    page.find('.avo-stock-bulk-stock').prop('disabled', total === 0);
    page.find('.avo-stock-delete-selected, .avo-stock-visibility-selected').prop('disabled', products === 0);
    page.find('.avo-stock-delete-count').text(total ? settings.selected.replace('%d', total) : '');
    page.find('.avo-stock-check-all').prop({
      checked: products > 0 && products === productChecks().length,
      indeterminate: products > 0 && products < productChecks().length,
    });
  };

  const selectedIds = () => productChecks().filter(':checked').add(variationChecks().filter(':checked')).map((_i, el) => $(el).val()).get();
  const selectedProductIds = () => productChecks().filter(':checked').map((_i, el) => $(el).val()).get();

  page.on('change', '.avo-stock-check', syncSelection);
  page.on('change', '.avo-stock-check-all', function () {
    productChecks().prop('checked', $(this).prop('checked'));
    syncSelection();
  });
  page.on('change', '.avo-stock-check-variation', function () {
    syncOptions($(this).closest('.avo-stock-variation').attr('data-parent-id'));
    syncSelection();
  });
  page.on('change', '.avo-stock-parent-all', function () {
    const parentId = $(this).closest('.avo-stock-options').attr('data-parent-id');
    variationRows(parentId).find('.avo-stock-check-variation').prop('checked', $(this).prop('checked'));
    syncOptions(parentId);
    syncSelection();
  });
  page.on('change', '.avo-stock-option', function () {
    const parentId = $(this).closest('.avo-stock-options').attr('data-parent-id');
    const token = $(this).attr('data-token');
    variationRows(parentId)
      .filter((_i, row) => ($(row).data('tokens') || []).includes(token))
      .find('.avo-stock-check-variation')
      .prop('checked', $(this).prop('checked'));
    syncOptions(parentId);
    syncSelection();
  });

  // Stock.
  const applyStock = (ids, status, confirmMessage) => {
    if (!ids.length) {
      window.alert(settings.noSelection);
      return;
    }
    if (confirmMessage && !window.confirm(confirmMessage)) {
      return;
    }
    const buttons = page.find('button');
    buttons.prop('disabled', true);
    notice.prop('hidden', true).empty();
    $.post(settings.ajaxUrl, { action: 'avo_set_stock', nonce: settings.nonce, ids, status })
      .done((response) => {
        if (!response?.success) {
          throw response;
        }
        $.each(response.data.items, (id, item) => {
          const row = page.find('.avo-stock-variation[data-variation-id="' + id + '"]');
          row.find('.avo-stock-leaf-badge').attr('class', 'avo-stock-control__badge avo-stock-leaf-badge ' + item.class).text(item.label);
          row.find('.avo-stock-toggle-leaf').attr('data-status', item.status).text(item.status === 'outofstock' ? settings.setIn : settings.setOut);
        });
        $.each(response.data.products, (id, summary) => {
          const row = page.find('.avo-stock-row[data-product-id="' + id + '"]');
          row.find('.avo-stock-summary').attr('class', 'avo-stock-control__badge avo-stock-summary ' + summary.class).text(summary.label);
          row.find('.avo-stock-toggle-product')
            .attr('data-all-out', summary.allOut ? '1' : '0')
            .text(summary.variable ? (summary.allOut ? settings.allIn : settings.allOut) : (summary.allOut ? settings.setIn : settings.setOut));
        });
        page.find('.avo-stock-delete-count').text(response.data.message);
      })
      .fail((xhr) => window.alert(xhr?.responseJSON?.data?.message || settings.error))
      .always(() => {
        buttons.prop('disabled', false);
        syncSelection();
      });
  };

  page.on('click', '.avo-stock-bulk-stock', function () {
    const status = $(this).attr('data-status');
    applyStock(selectedIds(), status, status === 'outofstock' ? settings.confirmSelectedOut : '');
  });
  page.on('click', '.avo-stock-toggle-product', function () {
    const button = $(this);
    const allOut = button.attr('data-all-out') === '1';
    const variable = button.attr('data-variable') === '1';
    applyStock([button.attr('data-product-id')], allOut ? 'instock' : 'outofstock', !allOut && variable ? settings.confirmAllOut : '');
  });
  page.on('click', '.avo-stock-toggle-leaf', function () {
    applyStock([$(this).attr('data-id')], $(this).attr('data-status') === 'outofstock' ? 'instock' : 'outofstock', '');
  });

  // Visibility.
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
    setVisibility(selectedProductIds(), $(this).attr('data-target'), settings.confirmPrivate);
  });
  page.on('click', '.avo-stock-visibility-one', function () {
    setVisibility([$(this).attr('data-product-id')], $(this).attr('data-target'), settings.confirmPrivateOne);
  });

  // Per-product structure: add a value and generate variations, rename a value, delete a value.
  const showNotice = (lines, type) => {
    notice.removeClass('notice-error notice-warning').addClass(type === 'error' ? 'notice-error' : 'notice-warning').empty();
    if (!lines.length) {
      notice.prop('hidden', true);
      return;
    }
    const list = $('<ul />').appendTo(notice);
    lines.forEach((text) => $('<li />').text(text).appendTo(list));
    notice.prop('hidden', false);
  };

  const replaceProductRows = (productId, html) => {
    const oldRow = page.find('.avo-stock-row[data-product-id="' + productId + '"]');
    const expanded = oldRow.find('.avo-stock-expand').attr('aria-expanded') === 'true';
    const rows = $($.parseHTML($.trim(html)));
    oldRow.before(rows);
    oldRow.remove();
    page.find('.avo-stock-variation[data-parent-id="' + productId + '"]').not(rows).remove();
    if (expanded) {
      rows.filter('.avo-stock-row').find('.avo-stock-expand').trigger('click');
    }
    syncSelection();
  };

  const structure = (data, scope) => {
    const buttons = page.find('button');
    buttons.prop('disabled', true);
    showNotice([], 'warning');
    $.post(settings.ajaxUrl, $.extend({ nonce: settings.nonce }, data))
      .done((response) => {
        if (!response?.success) {
          throw response;
        }
        replaceProductRows(response.data.productId, response.data.html);
        page.find('.avo-stock-delete-count').text(response.data.message);
        showNotice(response.data.notices || [], 'warning');
      })
      .fail((xhr) => showNotice([xhr?.responseJSON?.data?.message || settings.error], 'error'))
      .always(() => {
        page.find('button').prop('disabled', false);
        syncSelection();
      });
  };

  page.on('click', '.avo-structure-add', function () {
    const box = $(this).closest('.avo-stock-structure');
    const value = $.trim(box.find('.avo-structure-new').val());
    if (!value) {
      window.alert(settings.enterValue);
      return;
    }
    structure({
      action: 'avo_add_option_value',
      product_id: box.attr('data-product-id'),
      attribute: box.find('.avo-structure-attribute').val(),
      value,
    });
  });

  page.on('click', '.avo-structure-rename', function () {
    const button = $(this);
    const name = window.prompt(settings.renamePrompt.replace('%s', button.attr('data-label')), button.attr('data-label'));
    if (name === null || $.trim(name) === '') {
      return;
    }
    structure({
      action: 'avo_rename_option_value',
      product_id: button.closest('.avo-stock-options').attr('data-parent-id'),
      attribute: button.attr('data-attribute'),
      value: button.attr('data-value'),
      new_value: $.trim(name),
    });
  });

  page.on('click', '.avo-structure-delete', function () {
    const button = $(this);
    const parentId = button.closest('.avo-stock-options').attr('data-parent-id');
    const token = button.attr('data-attribute') + '=' + button.attr('data-value');
    const count = variationRows(parentId).filter((_i, row) => ($(row).data('tokens') || []).includes(token)).length;
    const message = count === 0
      ? settings.confirmRemoveValue.replace('%s', button.attr('data-label'))
      : settings.confirmDeleteValue.replace('%1$s', button.attr('data-label')).replace('%2$d', count);
    if (!window.confirm(message)) {
      return;
    }
    structure({
      action: 'avo_delete_option_value',
      product_id: parentId,
      attribute: button.attr('data-attribute'),
      value: button.attr('data-value'),
    });
  });

  // Deletion.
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

  page.on('click', '.avo-stock-delete-selected', () => trash(selectedProductIds(), settings.confirmDelete));
  page.on('click', '.avo-stock-delete-one', function () {
    trash([$(this).attr('data-product-id')], settings.confirmOne);
  });

  syncSelection();
});
