/* global ChairSurveyConfig, Quagga, Survey */
(function ($) {
  'use strict';

  let survey = null;
  let currentBarcode = null;
  let quaggaRunning = false;

  function showMessage(selector, text, time = 4000) {
    const el = $(selector);
    el.text(text).fadeIn();
    if (time) setTimeout(() => el.fadeOut(), time);
  }

  /* Load survey definition from REST and initialize SurveyJS */
  function loadSurveyDefinition() {
    return fetch(ChairSurveyConfig.restBase + '/survey', {
      headers: { 'Accept': 'application/json' }
    })
    .then(r => r.json())
    .then(def => {
      // Use SurveyJS to render
      Survey.StylesManager.applyTheme('defaultV2');
      survey = new Survey.Model(def);

      // Configure file upload handling
      survey.onUploadFiles.add((survey, options) => {
        const file = options.files[0];
        let formData = new FormData();
        formData.append('file', file);

        fetch(ChairSurveyConfig.restBase + '/upload', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'X-WP-Nonce': ChairSurveyConfig.nonce },
          body: formData
        })
        .then(r => r.json())
        .then(json => {
          if (json.url) {
            // SurveyJS expects callback of (status, files)
            options.callback('success', [{ file: file.name, content: json.url }]);
          } else {
            options.callback('error');
          }
        })
        .catch(() => options.callback('error'));
      });

      // Render into DOM
      $('#surveyContainer').html('');
      $('#surveyContainer').Survey({ model: survey });

      // hook for inline Scan button inside survey
      $(document).on('click', '#scanBarcodeBtn', function (e) {
        e.preventDefault();
        startInlineScanner();
      });
    });
  }

  /* Show meta info */
  function showMeta(barcode, updated_at) {
    $('#chair-barcode-display').text('Barcode: ' + barcode);
    if (updated_at) {
      const dt = new Date(updated_at + 'Z');
      $('#last-updated-display').text('Last updated: ' + dt.toLocaleString());
    } else {
      $('#last-updated-display').text('No prior data');
    }
  }

  /* Fetch chair data and populate survey */
  function fetchByBarcode(barcode) {
    currentBarcode = barcode;
    $('#scan-feedback').text('Looking up ' + barcode + '...');
    // Ensure survey loaded
    loadSurveyDefinition().then(() => {
      const url = ChairSurveyConfig.restBase + '/chair/' + encodeURIComponent(barcode);
      fetch(url, {
        method: 'GET',
        credentials: 'same-origin',
        headers: { 'X-WP-Nonce': ChairSurveyConfig.nonce, 'Accept': 'application/json' }
      })
      .then(r => r.json())
      .then(json => {
        if (json.found) {
          if (survey) survey.data = json.data || {};
          showMeta(barcode, json.updated_at);
        } else {
          if (survey) {
            survey.data = { chair_label: barcode, barcode: barcode };
          }
          showMeta(barcode, null);
        }
        $('#survey-section').show();
        $('#scan-feedback').text('Loaded ' + barcode);
      })
      .catch(err => {
        console.error(err);
        showMessage('#scan-feedback', 'Lookup failed: ' + (err.message || err));
      });
    })
    .catch(err => {
      console.error('Failed to load survey definition', err);
      showMessage('#scan-feedback', 'Failed to load survey definition');
    });
  }

  /* Save survey */
  function saveSurvey() {
    if (!currentBarcode) {
      showMessage('#save-feedback', 'No barcode selected.');
      return;
    }
    const payload = {
      barcode: currentBarcode,
      data: survey.data
    };

    fetch(ChairSurveyConfig.restBase + '/chair', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': ChairSurveyConfig.nonce
      },
      body: JSON.stringify(payload)
    })
    .then(r => r.json())
    .then(json => {
      if (json.saved) {
        showMessage('#save-feedback', 'Saved at ' + new Date(json.updated_at + 'Z').toLocaleString(), 5000);
        showMeta(currentBarcode, json.updated_at);
      } else {
        showMessage('#save-feedback', 'Save failed');
      }
    })
    .catch(err => {
      console.error(err);
      showMessage('#save-feedback', 'Save error: ' + (err.message || err));
    });
  }

  /* Quagga live scanner (page-level) */
  function startScanner() {
    if (quaggaRunning) return;
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      showMessage('#scan-feedback', 'Camera not available in this browser');
      return;
    }

    try {
      Quagga.init({
        inputStream: {
          name: 'Live',
          type: 'LiveStream',
          target: document.querySelector('#scanner-video'),
          constraints: { facingMode: 'environment', width: { min: 640 }, height: { min: 480 } }
        },
        decoder: {
          readers: ['code_128_reader','ean_reader','ean_8_reader','code_39_reader','upc_reader','upc_e_reader']
        },
        locate: true
      }, function(err) {
        if (err) {
          console.error(err);
          showMessage('#scan-feedback', 'Scanner init error: ' + err);
          return;
        }
        Quagga.start();
        quaggaRunning = true;
        showMessage('#scan-feedback', 'Scanner started');
      });

      Quagga.onDetected(function(result) {
        if (!result || !result.codeResult || !result.codeResult.code) return;
        const code = result.codeResult.code;
        // pause to avoid duplicates
        try { Quagga.pause && Quagga.pause(); } catch(e) { try { Quagga.stop(); } catch(e2) {} }
        quaggaRunning = false;
        showMessage('#scan-feedback', 'Scanned: ' + code, 2000);
        fetchByBarcode(code);
        // resume after short delay
        setTimeout(function() {
          try { Quagga.start(); quaggaRunning = true; } catch(e) {}
        }, 1500);
      });
    } catch (e) {
      console.error(e);
      showMessage('#scan-feedback', 'Scanner failed to start');
    }
  }

  function stopScanner() {
    try { Quagga.stop(); } catch (e) {}
    quaggaRunning = false;
    showMessage('#scan-feedback', 'Scanner stopped');
  }

  /* Inline scanner for survey's Scan Barcode button */
  function startInlineScanner() {
    const modal = document.getElementById('barcodeScannerModal');
    modal.style.display = 'block';

    try {
      Quagga.init({
        inputStream: {
          name: 'Live',
          type: 'LiveStream',
          target: document.querySelector('#barcodeScannerVideo'),
          constraints: { facingMode: 'environment' }
        },
        decoder: {
          readers: ['code_128_reader','ean_reader','ean_8_reader','code_39_reader']
        },
        locate: true
      }, function(err) {
        if (err) {
          alert('Camera init failed: ' + err);
          modal.style.display = 'none';
          return;
        }
        Quagga.start();
      });

      Quagga.onDetected(function (result) {
        let code = result.codeResult && result.codeResult.code;
        if (!code) return;
        // stop and close
        try { Quagga.stop(); } catch (e) {}
        modal.style.display = 'none';

        // set in survey
        if (survey) {
          survey.setValue('barcode', code);
          // also set chair_label if empty
          if (!survey.getValue('chair_label')) survey.setValue('chair_label', code);
        }
        // Load chair data into survey
        loadChairDataIntoSurvey(code);
      });
    } catch (e) {
      console.error(e);
      alert('Scanner error');
      modal.style.display = 'none';
    }
  }

  function loadChairDataIntoSurvey(code) {
    fetch(ChairSurveyConfig.restBase + '/chair/' + encodeURIComponent(code), {
      headers: { 'X-WP-Nonce': ChairSurveyConfig.nonce, 'Accept': 'application/json' },
      credentials: 'same-origin'
    })
    .then(r => r.json())
    .then(json => {
      if (json.found) {
        // merge values
        const d = json.data || {};
        Object.keys(d).forEach(k => survey.setValue(k, d[k]));
        currentBarcode = code;
        showMeta(code, json.updated_at);
        $('#survey-section').show();
      } else {
        // no record: set barcode / chair_label only
        survey.setValue('barcode', code);
        survey.setValue('chair_label', code);
        currentBarcode = code;
        showMeta(code, null);
        $('#survey-section').show();
      }
    })
    .catch(err => {
      console.error(err);
      alert('Error loading data: ' + err);
    });
  }

  $(document).ready(function() {
    // Preload survey definition (so inline scan works instantly)
    loadSurveyDefinition();

    $('#start-scanner').on('click', function(e) { e.preventDefault(); startScanner(); });
    $('#stop-scanner').on('click', function(e) { e.preventDefault(); stopScanner(); });

    $('#load-barcode').on('click', function(e) {
      e.preventDefault();
      const val = $('#manual-barcode').val().trim();
      if (!val) { showMessage('#scan-feedback', 'Enter a barcode'); return; }
      fetchByBarcode(val);
    });

    $('#save-survey').on('click', function(e) {
      e.preventDefault();
      if (!survey) { showMessage('#save-feedback', 'Survey not ready'); return; }
      // ensure barcode is set
      if (!currentBarcode && survey.getValue('barcode')) currentBarcode = survey.getValue('barcode');
      if (!currentBarcode) { showMessage('#save-feedback', 'Please scan or enter a barcode'); return; }
      saveSurvey();
    });

    $('#reset-survey').on('click', function(e) {
      e.preventDefault();
      if (confirm('Reset survey answers?')) survey.clear();
    });

    // Close inline scanner
    $(document).on('click', '#closeScanner', function(e) {
      e.preventDefault();
      try { Quagga.stop(); } catch(e) {}
      document.getElementById('barcodeScannerModal').style.display = 'none';
    });

  });

})(jQuery);
