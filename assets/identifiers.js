jQuery(function ($) {
  const settings = window.avoIdentifiers || {};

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
    page.find('.avo-stock-delete-selected').prop('disabled', picked === 0);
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

  syncSelection();
});
