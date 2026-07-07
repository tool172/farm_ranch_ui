/**
 * @file
 * Wraps the ranch animal-list exposed filter form in a collapsible <details>
 * (collapsed by default; auto-opens only when a filter is already applied, so
 * active filters stay visible) so the filters can be shown/hidden like the
 * /plans view. Fully defensive.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.ranchFilterCollapse = {
    attach: function (context) {
      try {
        var forms = once('ranch-filter', '.ranch-dashboard .views-exposed-form', context);
        forms.forEach(function (form) {
          form.classList.add('ranch-exposed');

          // Collapsible container for the filter fields only.
          var details = document.createElement('details');
          details.className = 'ranch-filter';
          // Collapsed by default; open only when a filter is already applied.
          details.open = /[?&](breed|sex|name)(\[\])?=/.test(window.location.search);
          var summary = document.createElement('summary');
          summary.textContent = Drupal.t('Filters');
          details.appendChild(summary);
          var fields = document.createElement('div');
          fields.className = 'ranch-filter-fields';
          details.appendChild(fields);

          // Move the actual filter fields into the collapsible section.
          form.querySelectorAll('.form-item--breed, .form-item--sex, .form-item--name').forEach(function (item) {
            fields.appendChild(item);
          });

          // Keep rows-per-page and the Apply/Reset actions always visible, on a
          // row above the table.
          var rows = document.createElement('div');
          rows.className = 'ranch-rows';
          form.querySelectorAll('.form-item--items-per-page, .form-actions').forEach(function (item) {
            rows.appendChild(item);
          });

          form.appendChild(details);
          form.appendChild(rows);
        });
      }
      catch (e) {
        // Never break the page.
      }
    }
  };
}(Drupal, once));
