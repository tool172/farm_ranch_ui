/**
 * @file
 * farmOS-map behavior for the Fields & Pastures map: draws the pastures as a
 * GeoJSON layer and shows the head count in a tooltip on hover. The GeoJSON
 * (name + head count per pasture) is provided by the controller via
 * drupalSettings.farmRanchUi.pastures.
 *
 * Uses only standard OpenLayers map methods (forEachFeatureAtPixel + a plain
 * HTML tooltip) and is fully wrapped, so it can never break the map.
 */
(function () {
  'use strict';

  if (!window.farmOS || !window.farmOS.map) {
    return;
  }

  window.farmOS.map.behaviors.ranch_pasture_labels = {
    attach: function (instance) {
      try {
        var settings = (window.drupalSettings && window.drupalSettings.farmRanchUi) || {};
        var featureCollection = settings.pastures;
        if (!featureCollection || !featureCollection.features || !featureCollection.features.length) {
          return;
        }

        var layer = instance.addLayer('geojson', {
          title: 'Cattle per pasture',
          geojson: featureCollection,
          color: 'orange',
        });

        instance.zoomToVectors();

        // Hover tooltip showing the head count for the pasture under the cursor.
        var map = instance.map;
        var viewport = map.getViewport();

        var tooltip = document.createElement('div');
        tooltip.className = 'ranch-pasture-tooltip';
        var s = tooltip.style;
        s.position = 'absolute';
        s.pointerEvents = 'none';
        s.display = 'none';
        s.background = 'rgba(26, 26, 26, 0.9)';
        s.color = '#fff';
        s.padding = '3px 8px';
        s.borderRadius = '4px';
        s.fontSize = '12px';
        s.fontWeight = '500';
        s.whiteSpace = 'nowrap';
        s.zIndex = '10';
        s.transform = 'translate(-50%, calc(-100% - 10px))';
        viewport.appendChild(tooltip);

        map.on('pointermove', function (evt) {
          if (evt.dragging) {
            tooltip.style.display = 'none';
            return;
          }
          var hit = null;
          map.forEachFeatureAtPixel(evt.pixel, function (feature, featureLayer) {
            if (featureLayer === layer) {
              hit = feature;
              return true;
            }
            return false;
          });

          if (hit) {
            tooltip.textContent = hit.get('name') + ' — ' + hit.get('count') + ' head';
            tooltip.style.left = evt.pixel[0] + 'px';
            tooltip.style.top = evt.pixel[1] + 'px';
            tooltip.style.display = 'block';
            viewport.style.cursor = 'pointer';
          }
          else {
            tooltip.style.display = 'none';
            viewport.style.cursor = '';
          }
        });
      }
      catch (e) {
        // Never break the map.
      }
    },
    weight: 100,
  };
}());
