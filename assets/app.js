(function () {
  "use strict";

  const wilayahEl = document.getElementById("wilayah-data");
  const wilayah = wilayahEl ? JSON.parse(wilayahEl.textContent || "[]") : [];

  const searchDesa = document.getElementById("search-desa");
  const locationForm = document.getElementById("form-wilayah");
  const kecSelect = document.getElementById("select-kecamatan");
  const desaSelect = document.getElementById("select-desa");
  const syncKecDesaBtn = document.getElementById("btn-sync-kec-desa");
  const syncStatus = document.getElementById("sync-status");

  // Flatten lookup map for quick village search ("Blater - Kec. Kalimanah")
  const flatVillages = [];
  wilayah.forEach((k) => {
    (k.villages || []).forEach((v) => {
      flatVillages.push({
        adm3: k.code,
        kecamatan: k.name,
        adm4: v.code,
        desa: v.name,
        label: v.name + " (Kec. " + k.name + ")"
      });
    });
  });

  function populateDesaForKecamatan(adm3, preferredAdm4) {
    if (!desaSelect) return;
    const found = wilayah.find((k) => k.code === adm3);
    desaSelect.innerHTML = "";
    if (!found || !Array.isArray(found.villages)) {
      return;
    }
    found.villages.forEach((v) => {
      const opt = document.createElement("option");
      opt.value = v.code;
      opt.textContent = v.name;
      if (preferredAdm4 && v.code === preferredAdm4) {
        opt.selected = true;
      }
      desaSelect.appendChild(opt);
    });
  }

  // Populate Desa dropdown when Kecamatan changes
  if (kecSelect && desaSelect && wilayah.length > 0) {
    kecSelect.addEventListener("change", function () {
      populateDesaForKecamatan(kecSelect.value, null);
    });
  }

  // Quick search Desa/Kelurahan -> sync dropdowns and submit
  if (searchDesa && kecSelect && desaSelect) {
    searchDesa.addEventListener("change", function () {
      const val = searchDesa.value.trim().toLowerCase();
      if (!val) return;
      const match =
        flatVillages.find((item) => item.label.toLowerCase() === val) ||
        flatVillages.find((item) => item.desa.toLowerCase() === val) ||
        flatVillages.find((item) => item.label.toLowerCase().includes(val));

      if (match) {
        kecSelect.value = match.adm3;
        populateDesaForKecamatan(match.adm3, match.adm4);
        if (locationForm) {
          locationForm.submit();
        }
      }
    });
  }

  function showStatus(el, kind, text) {
    if (!el) return;
    el.className = "status-box " + kind;
    el.textContent = text;
    el.classList.remove("hidden");
  }

  // Live Sync all villages inside selected Kecamatan into SQLite (safe within BMKG 60 req/min)
  if (syncKecDesaBtn && syncStatus) {
    syncKecDesaBtn.addEventListener("click", async function () {
      const adm3 = kecSelect ? kecSelect.value : "";
      if (!adm3) return;
      syncKecDesaBtn.disabled = true;
      const origLabel = syncKecDesaBtn.textContent;
      syncKecDesaBtn.textContent = "Menyinkronkan desa...";
      showStatus(
        syncStatus,
        "status-info",
        "Sedang mengambil data terbaru dari BMKG untuk seluruh desa/kelurahan di kecamatan terpilih..."
      );

      try {
        const resp = await fetch("prakiraan-cuaca.php?action=sync&scope=kecamatan_desa&adm3=" + encodeURIComponent(adm3), {
          headers: { Accept: "application/json" }
        });
        const json = await resp.json();
        if (!resp.ok || !json.ok) {
          showStatus(syncStatus, "status-err", "Gagal sinkronisasi: " + (json.error || "Respons server bermasalah."));
        } else {
          showStatus(
            syncStatus,
            "status-ok",
            "Sinkronisasi selesai: " + json.success_adm4 + "/" + json.total_adm4 + " desa diperbarui (" + json.total_rows + " baris disimpan ke arsip). Memuat ulang ringkasan..."
          );
          setTimeout(() => {
            window.location.reload();
          }, 900);
        }
      } catch (err) {
        showStatus(syncStatus, "status-err", "Kesalahan jaringan saat sinkronisasi: " + err.message);
      } finally {
        syncKecDesaBtn.disabled = false;
        syncKecDesaBtn.textContent = origLabel;
      }
    });
  }

  // Export Range, Scope & Preview Controls
  const expRange = document.getElementById("export-range");
  const customRangeWrap = document.getElementById("custom-date-wrap");
  const expScope = document.getElementById("export-scope");
  const expAdm3Wrap = document.getElementById("export-adm3-wrap");
  const expAdm4Wrap = document.getElementById("export-adm4-wrap");
  const expAdm3 = document.getElementById("export-adm3");
  const expAdm4 = document.getElementById("export-adm4");
  const expFormat = document.getElementById("export-format");
  const expStart = document.getElementById("export-start");
  const expEnd = document.getElementById("export-end");
  const previewBtn = document.getElementById("btn-preview-archive");
  const previewState = document.getElementById("archive-preview-state");
  const previewBody = document.getElementById("archive-preview-body");
  const previewTableWrap = document.getElementById("archive-table-wrap");
  const previewCount = document.getElementById("archive-preview-count");

  function toggleCustomDates() {
    if (!expRange || !customRangeWrap) return;
    customRangeWrap.classList.toggle("hidden", expRange.value !== "custom");
  }

  function toggleScopePickers() {
    if (!expScope) return;
    if (expAdm3Wrap) {
      expAdm3Wrap.classList.toggle("hidden", expScope.value !== "kecamatan");
    }
    if (expAdm4Wrap) {
      expAdm4Wrap.classList.toggle("hidden", expScope.value !== "desa");
    }
  }

  if (expRange) {
    expRange.addEventListener("change", () => {
      toggleCustomDates();
      refreshArchivePreview();
    });
    toggleCustomDates();
  }
  if (expScope) {
    expScope.addEventListener("change", () => {
      toggleScopePickers();
      refreshArchivePreview();
    });
    toggleScopePickers();
  }
  if (expAdm3) expAdm3.addEventListener("change", refreshArchivePreview);
  if (expAdm4) expAdm4.addEventListener("change", refreshArchivePreview);
  if (expStart) expStart.addEventListener("change", refreshArchivePreview);
  if (expEnd) expEnd.addEventListener("change", refreshArchivePreview);
  if (previewBtn) previewBtn.addEventListener("click", refreshArchivePreview);

  function buildExportQuery(action) {
    const params = new URLSearchParams();
    params.set("action", action);
    params.set("range", expRange ? expRange.value : "7d");
    params.set("scope", expScope ? expScope.value : "desa");
    if (expFormat) params.set("format", expFormat.value);
    if (expAdm3) params.set("adm3", expAdm3.value);
    if (expAdm4) params.set("adm4", expAdm4.value);
    if (expRange && expRange.value === "custom") {
      if (expStart && expStart.value) params.set("start", expStart.value);
      if (expEnd && expEnd.value) params.set("end", expEnd.value);
    }
    return "prakiraan-cuaca.php?" + params.toString();
  }

  async function refreshArchivePreview() {
    if (!previewState || !previewBody || !previewTableWrap) return;
    previewState.className = "status-box status-info";
    previewState.textContent = "Memuat pratinjau data arsip...";
    previewState.classList.remove("hidden");

    try {
      const resp = await fetch(buildExportQuery("preview"), {
        headers: { Accept: "application/json" }
      });
      const json = await resp.json();
      if (!resp.ok || !json.ok) {
        previewState.className = "status-box status-err";
        previewState.textContent = "Gagal memuat arsip: " + (json.error || "Terjadi kesalahan.");
        previewTableWrap.classList.add("hidden");
        return;
      }

      if (previewCount) {
        previewCount.textContent = json.total + " baris tersedia (" + json.range.start_date + " s/d " + json.range.end_date + ")";
      }

      previewBody.innerHTML = "";
      if (!json.rows || json.rows.length === 0) {
        previewState.className = "status-box status-warn";
        if (json.range && json.range.past_only) {
          previewState.textContent = "Belum ada arsip untuk rentang " + json.range.label + " (data sampai kemarin). Data hari-hari sebelumnya akan otomatis masuk setelah sistem berjalan melewati hari berikutnya.";
        } else {
          previewState.textContent = "Belum ada data arsip pada rentang " + json.range.label + " untuk wilayah ini. Klik Simpan Semua Desa di Kec. Ini atau buka desa tersebut terlebih dahulu.";
        }
        previewTableWrap.classList.add("hidden");
        return;
      }

      previewState.classList.add("hidden");
      previewTableWrap.classList.remove("hidden");

      json.rows.forEach((row) => {
        const tr = document.createElement("tr");
        const cells = [
          { label: "Waktu (WIB)", val: row.local_datetime || "-" },
          { label: "Wilayah", val: (row.desa || "-") + ", " + (row.kecamatan || "-") },
          { label: "Cuaca", val: row.weather_desc || "-" },
          { label: "Suhu", val: (row.t ?? "-") + " °C" },
          { label: "Kelembapan", val: (row.hu ?? "-") + "%" },
          { label: "Hujan", val: (row.tp ?? "0") + " mm" },
          { label: "Angin", val: (row.ws ?? "-") + " km/j (" + (row.wd || "-") + ")" }
        ];
        cells.forEach((c) => {
          const td = document.createElement("td");
          td.setAttribute("data-label", c.label);
          td.textContent = c.val;
          tr.appendChild(td);
        });
        previewBody.appendChild(tr);
      });
    } catch (err) {
      previewState.className = "status-box status-err";
      previewState.textContent = "Gagal memuat pratinjau: " + err.message;
      previewTableWrap.classList.add("hidden");
    }
  }

  // Periodic Browser Auto-Download Scheduler
  const autoSelect = document.getElementById("auto-export-interval");
  const autoSaveBtn = document.getElementById("btn-save-auto-export");
  const autoStatusEl = document.getElementById("auto-export-status");
  const STORAGE_KEY = "pbg_cuaca_auto_export_v1";

  function readAutoCfg() {
    try {
      return JSON.parse(localStorage.getItem(STORAGE_KEY) || "null");
    } catch (_) {
      return null;
    }
  }

  function formatHours(ms) {
    const mins = Math.max(1, Math.round(ms / 60000));
    if (mins >= 60) {
      return Math.round(mins / 60) + " jam";
    }
    return mins + " menit";
  }

  function renderAutoStatus() {
    if (!autoStatusEl || !autoSelect) return;
    const cfg = readAutoCfg();
    if (!cfg || !cfg.hours) {
      autoStatusEl.textContent = "Unduh otomatis di browser belum aktif. Pilih interval lalu klik Aktifkan Jadwal.";
      return;
    }
    autoSelect.value = String(cfg.hours);
    const nextAt = cfg.lastRunAt + cfg.hours * 3600 * 1000;
    const remaining = nextAt - Date.now();
    const scopeText = cfg.scope === "desa" ? "desa " + (cfg.adm4 || "-") : cfg.scope;
    const rangeLabels = {
      past_3d: "3 hari sebelumnya",
      past_7d: "7 hari sebelumnya",
      past_30d: "30 hari sebelumnya",
      "7d": "7 hari gabungan",
      "30d": "30 hari gabungan",
      "3d": "3 hari ke depan"
    };
    const rangeText = rangeLabels[cfg.range] || "7 hari";
    if (remaining <= 0) {
      autoStatusEl.textContent = "Jadwal aktif (" + scopeText + ", " + rangeText + ", setiap " + cfg.hours + " jam). Waktunya ekspor berkala sekarang.";
    } else {
      autoStatusEl.textContent = "Jadwal aktif: ekspor " + rangeText + " (" + cfg.format.toUpperCase() + ", " + scopeText + ") setiap " + cfg.hours + " jam. Berikutnya dalam ~" + formatHours(remaining) + ".";
    }
  }

  function triggerPeriodicDownloadIfDue() {
    const cfg = readAutoCfg();
    if (!cfg || !cfg.hours) return;
    const intervalMs = cfg.hours * 3600 * 1000;
    if (Date.now() - cfg.lastRunAt >= intervalMs) {
      cfg.lastRunAt = Date.now();
      localStorage.setItem(STORAGE_KEY, JSON.stringify(cfg));
      const params = new URLSearchParams({
        action: "export",
        range: cfg.range || "7d",
        scope: cfg.scope || "desa",
        format: cfg.format || "csv",
        adm3: cfg.adm3 || (expAdm3 ? expAdm3.value : ""),
        adm4: cfg.adm4 || (expAdm4 ? expAdm4.value : "")
      });
      const link = document.createElement("a");
      link.href = "prakiraan-cuaca.php?" + params.toString();
      link.download = "";
      document.body.appendChild(link);
      link.click();
      link.remove();
      renderAutoStatus();
    }
  }

  if (autoSaveBtn && autoSelect) {
    autoSaveBtn.addEventListener("click", function () {
      const hours = Number(autoSelect.value || 0);
      if (!hours) {
        localStorage.removeItem(STORAGE_KEY);
        renderAutoStatus();
        return;
      }
      const cfg = {
        hours: hours,
        range: expRange ? (expRange.value === "custom" ? "7d" : expRange.value) : "7d",
        scope: expScope ? expScope.value : "desa",
        adm3: expAdm3 ? expAdm3.value : "",
        adm4: expAdm4 ? expAdm4.value : "",
        format: expFormat ? expFormat.value : "csv",
        lastRunAt: Date.now()
      };
      localStorage.setItem(STORAGE_KEY, JSON.stringify(cfg));
      renderAutoStatus();
    });
    renderAutoStatus();
    setInterval(triggerPeriodicDownloadIfDue, 60000);
  }

  // Copy command buttons
  document.querySelectorAll("[data-copy-target]").forEach((btn) => {
    btn.addEventListener("click", async function () {
      const targetId = btn.getAttribute("data-copy-target");
      const target = targetId ? document.getElementById(targetId) : null;
      if (!target) return;
      const orig = btn.textContent;
      try {
        await navigator.clipboard.writeText(target.textContent.trim());
        btn.textContent = "Perintah Disalin";
      } catch (_) {
        btn.textContent = "Gagal Menyalin";
      }
      setTimeout(() => {
        btn.textContent = orig;
      }, 1800);
    });
  });
})();
