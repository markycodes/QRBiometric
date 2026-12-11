(function () {
  "use strict";

  const app = document.getElementById("app");
  const toast = document.getElementById("toast");
  let activeView = "overview";
  let toastTimer;
  let activeKioskId = null;
  let kioskAttendanceScanTimer = null;
  let kioskAttendanceDismissTimer = null;
  let kioskClockTimer = null;
  let profilePhotoPreviewUrl = null;
  let scannerControls;
  let scannerBusy = false;

  const icon = {
    logo: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3.5v2M12 18.5v2M3.5 12h2m13 0h2M6 6l1.4 1.4m9.2 9.2L18 18m0-12-1.4 1.4m-9.2 9.2L6 18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><circle cx="12" cy="12" r="4.3" stroke="currentColor" stroke-width="1.8"/></svg>',
    moon: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M20.2 15.1A8.6 8.6 0 0 1 8.9 3.8 8.6 8.6 0 1 0 20.2 15.1Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    dashboard: "▦",
    employees: "♙",
    attendance: "◷",
    kiosk: "▣"
  };
  const weekdays = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];
  const escapeHtml = (value) => String(value ?? "").replace(/[&<>"']/g, (char) => ({
    "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"
  })[char]);
  const initials = (name) => String(name || "?").trim().split(/\s+/).slice(0, 2).map((part) => part[0] || "").join("").toUpperCase();

  function syncThemeControls() {
    const isDark = document.documentElement.dataset.theme === "dark";
    document.querySelectorAll("[data-theme-toggle]").forEach((button) => {
      button.innerHTML = `<span class="brand-mark">${isDark ? icon.moon : icon.logo}</span><span class="brand-name">${isDark ? "nightmark" : "daymark"}</span>`;
      button.setAttribute("aria-label", `Switch to ${isDark ? "Daymark light mode" : "Nightmark dark mode"}`);
      button.setAttribute("aria-pressed", String(isDark));
    });
    const favicon = document.getElementById("theme-favicon");
    if (favicon) {
      favicon.href = isDark ? favicon.dataset.darkHref : favicon.dataset.lightHref;
    }

    document.querySelector('meta[name="theme-color"]')?.setAttribute("content", isDark ? "#10151f" : "#f5f7fb");
    document.title = `${isDark ? "Nightmark" : "Daymark"} — Workforce attendance`;
  }

  async function createTeacher(event, user) {
    event.preventDefault();
    const form = event.currentTarget;
    const error = document.getElementById("teacher-create-error");
    const button = form.querySelector('button[type="submit"]');
    error.textContent = "";
    button.disabled = true;
    try {
      const name = String(new FormData(form).get("name") || "").trim();
      await api("/api/admin/teachers", { method: "POST", body: JSON.stringify({ name }) });
      await renderDashboard(user);
      showToast("Teacher added.");
    } catch (requestError) {
      error.textContent = requestError.message || "Could not add this teacher.";
      button.disabled = false;
    }
  }

  async function deleteTeacher(id, name, user) {
    if (!window.confirm(`Remove "${name}" from available teachers? Students assigned to this teacher will need to choose again.`)) return;
    try {
      await api(`/api/admin/teachers/${encodeURIComponent(id)}`, { method: "DELETE" });
      await renderDashboard(user);
      showToast("Teacher removed.");
    } catch (error) {
      showToast(error.message || "Could not remove this teacher.");
    }
  }

  function studentRows(students) {
    if (!students.length) return `<div class="empty-state">No students found for this teacher filter.</div>`;
    return `<div class="table-wrap"><table><thead><tr><th>Student</th><th>Course</th><th>Teacher</th><th>Registered</th></tr></thead><tbody>${students.map((student) => `<tr><td><div class="person-cell"><div class="person-meta"><strong>${escapeHtml(student.name)}</strong><span>${escapeHtml(student.email)}</span></div></div></td><td>${escapeHtml(student.courseName || "Not selected")}</td><td>${escapeHtml(student.teacherName || "Not selected")}</td><td>${formatDate(new Date(student.createdAt), { month: "short", day: "numeric", year: "numeric" })}</td></tr>`).join("")}</tbody></table></div>`;
  }

  function toggleTheme(button) {
    const rect = button.querySelector(".brand-mark").getBoundingClientRect();
    const root = document.documentElement;
    root.style.setProperty("--theme-transition-x", `${rect.left + rect.width / 2}px`);
    root.style.setProperty("--theme-transition-y", `${rect.top + rect.height / 2}px`);
    const updateTheme = () => {
      root.dataset.theme = root.dataset.theme === "dark" ? "light" : "dark";
      localStorage.setItem("daymark.theme", root.dataset.theme);
      syncThemeControls();
    };

    if (document.startViewTransition && !window.matchMedia("(prefers-reduced-motion: reduce)").matches) {
      document.startViewTransition(updateTheme);
    } else {
      updateTheme();
    }
  }

  app.addEventListener("click", (event) => {
    if (!(event.target instanceof Element)) return;
    const toggle = event.target.closest("[data-theme-toggle]");
    if (toggle) toggleTheme(toggle);
  });
  document.addEventListener("fullscreenchange", () => {
    const qrDisplay = document.getElementById("kiosk-qr-display");
    const fullscreenButton = document.getElementById("kiosk-qr-fullscreen");
    if (!qrDisplay || !fullscreenButton) return;
    const isFullscreen = document.fullscreenElement === qrDisplay;
    const label = isFullscreen ? "Exit full screen" : "Enter full screen";
    fullscreenButton.setAttribute("aria-label", label);
    fullscreenButton.title = label;
  });
  syncThemeControls();

  function dashboardViewKey(user) {
    return `daymark.dashboard-view.${user.id}`;
  }

  function setActiveView(view, user) {
    activeView = view;
    sessionStorage.setItem(dashboardViewKey(user), view);
  }

  async function api(url, options = {}) {
    const response = await fetch(url, {
      credentials: "same-origin",
      ...options,
      headers: {
        "Accept": "application/json",
        "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]')?.content || "",
        ...(options.body && !(options.body instanceof FormData) ? { "Content-Type": "application/json" } : {}),
        ...options.headers
      }
    });
    if (response.status === 204) return null;
    const body = await response.json();
    if (!response.ok) {
      const validationMessage = body.errors && Object.values(body.errors).flat()[0];
      const error = new Error(body.error || validationMessage || body.message || "The request could not be completed.");
      error.status = response.status;
      throw error;
    }
    if (body.csrfToken) {
      document.querySelector('meta[name="csrf-token"]')?.setAttribute("content", body.csrfToken);
    }
    return body;
  }

  function profileAvatar(user) {
    return user.profilePhotoUrl
      ? `<img class="avatar profile-photo-avatar" src="${escapeHtml(user.profilePhotoUrl)}" alt="${escapeHtml(user.name)} profile photo">`
      : `<span class="avatar">${escapeHtml(initials(user.name))}</span>`;
  }

  function skeletonLine(className = "") {
    return `<div class="skeleton ${className}" aria-hidden="true"></div>`;
  }

  function skeletonPageHeading(withPill = false) {
    return `<div class="skeleton-page-heading"><div>${skeletonLine("skeleton-title")}${skeletonLine("skeleton-subtitle")}</div>${withPill ? skeletonLine("skeleton-pill") : ""}</div>`;
  }

  function skeletonTable(columns, rows = 5) {
    const header = `<div class="skeleton-table-row skeleton-table-head">${columns.map((_, index) => skeletonLine(`skeleton-cell skeleton-cell-${index % 4}`)).join("")}</div>`;
    const body = Array.from({ length: rows }, () => `<div class="skeleton-table-row">${columns.map((_, index) => skeletonLine(`skeleton-cell skeleton-cell-${index % 4}`)).join("")}</div>`).join("");
    return `<div class="skeleton-table" style="--skeleton-columns:${columns.length}" aria-hidden="true">${header}${body}</div>`;
  }

  function skeletonPanel(columnCount = 7) {
    return `<section class="panel skeleton-panel-card" aria-hidden="true">
      <div class="panel-header"><div>${skeletonLine("skeleton-panel-title")}${skeletonLine("skeleton-panel-description")}</div>${skeletonLine("skeleton-panel-action")}</div>
      ${skeletonTable(Array.from({ length: columnCount }), 4)}
    </section>`;
  }

  function dashboardLoadingSkeleton(view, user) {
    let content;
    if (user.role === "admin" && view === "employees") {
      content = `${skeletonPageHeading(true)}
        <section class="panel skeleton-form-card" aria-hidden="true"><div class="panel-header">${skeletonLine("skeleton-panel-title")}</div><div class="skeleton-form-grid">${Array.from({ length: 3 }, () => skeletonLine("skeleton-input")).join("")}${skeletonLine("skeleton-button")}</div></section>
        ${skeletonPanel(5)}`;
    } else if (user.role === "admin" && (view === "attendance" || view === "student-attendance")) {
      content = `${skeletonPageHeading(true)}${skeletonPanel()}`;
    } else if (user.role === "admin" && view === "payroll") {
      content = `${skeletonPageHeading(true)}
        <div class="loading-stats">${Array.from({ length: 6 }, () => skeletonLine("skeleton-stat")).join("")}</div>
        ${skeletonPanel(8)}`;
    } else if (user.role === "admin" && view === "courses") {
      content = `${skeletonPageHeading(true)}
        <section class="panel skeleton-form-card" aria-hidden="true"><div class="panel-header">${skeletonLine("skeleton-panel-title")}</div><div class="skeleton-course-form">${skeletonLine("skeleton-input")}${skeletonLine("skeleton-button")}</div></section>
        <section class="panel skeleton-course-list" aria-hidden="true">${Array.from({ length: 4 }, () => skeletonLine("skeleton-course-row")).join("")}</section>`;
    } else if (user.role === "admin") {
      content = `${skeletonPageHeading(true)}
        <div class="loading-stats">${Array.from({ length: 4 }, () => skeletonLine("skeleton-stat")).join("")}</div>
        ${skeletonPanel()}`;
    } else if (view === "profile") {
      content = `${skeletonPageHeading()}
        <section class="panel skeleton-form-card" aria-hidden="true"><div class="panel-header">${skeletonLine("skeleton-panel-title")}${skeletonLine("skeleton-panel-description")}</div><div class="skeleton-profile-form"><div class="skeleton-photo"></div>${skeletonLine("skeleton-input")}${skeletonLine("skeleton-button")}</div></section>
        <section class="panel skeleton-form-card" aria-hidden="true"><div class="panel-header">${skeletonLine("skeleton-panel-title")}${skeletonLine("skeleton-panel-description")}</div><div class="skeleton-password-form">${Array.from({ length: 3 }, () => skeletonLine("skeleton-input")).join("")}${skeletonLine("skeleton-button")}</div></section>`;
    } else if (view === "history") {
      content = `${skeletonPageHeading(true)}${skeletonPanel()}`;
    } else if (view === "salary") {
      content = `${skeletonPageHeading(true)}
        <div class="loading-stats">${Array.from({ length: 4 }, () => skeletonLine("skeleton-stat")).join("")}</div>
        ${skeletonPanel(7)}`;
    } else {
      content = `<section class="skeleton-banner" aria-hidden="true"><div>${skeletonLine("skeleton-banner-title")}${skeletonLine("skeleton-banner-copy")}${skeletonLine("skeleton-banner-copy short")}</div>${skeletonLine("skeleton-banner-button")}</section>
        <section class="panel skeleton-scanner" aria-hidden="true"><div class="panel-header">${skeletonLine("skeleton-panel-title")}${skeletonLine("skeleton-panel-description")}</div><div class="skeleton-scanner-content"><div class="skeleton-camera"></div><div>${skeletonLine("skeleton-panel-description")}${skeletonLine("skeleton-button")}</div></div></section>
        <div class="loading-stats employee-stats">${Array.from({ length: 4 }, () => skeletonLine("skeleton-stat")).join("")}</div>
        ${skeletonPanel()}`;
    }

    return `<div class="loading-page" role="status" aria-label="Loading ${escapeHtml(view)}"><span class="sr-only">Loading page</span>${content}</div>`;
  }

  async function renderProfilePage(user) {
    const page = document.getElementById("page-content");
    if (profilePhotoPreviewUrl) {
      URL.revokeObjectURL(profilePhotoPreviewUrl);
      profilePhotoPreviewUrl = null;
    }
    page.innerHTML = dashboardLoadingSkeleton("profile", user);
    const [{ user: profile }, { courses }, { teachers }] = await Promise.all([
      api("/api/profile"),
      user.role === "student" ? api("/api/courses") : Promise.resolve({ courses: [] }),
      user.role === "student" ? api("/api/teachers") : Promise.resolve({ teachers: [] })
    ]);
    const isStudent = profile.role === "student";
    const isEmployee = profile.role === "employee";
    const needsProfile = isStudent && (!profile.courseId || !profile.teacherId);
    const canCompleteProfile = courses.length > 0 && teachers.length > 0;
    const companyStartDate = profile.employmentStartDate
      ? formatDate(new Date(`${profile.employmentStartDate}T12:00:00`), { month: "long", day: "numeric", year: "numeric" })
      : "Not set";
    let thirteenthMonth = null;
    let thirteenthMonthError = "";
    if (isEmployee) {
      try {
        const salary = await api(`/api/attendance/salary?month=${encodeURIComponent(currentMonthValue())}`);
        if (!salary?.thirteenthMonth) {
          throw new Error("The server did not return a 13th-month estimate.");
        }
        thirteenthMonth = salary.thirteenthMonth;
      } catch (error) {
        thirteenthMonthError = error instanceof Error && error.message
          ? error.message
          : "Could not load your 13th-month estimate.";
      }
    }
    page.innerHTML = `
      <div class="page-heading"><div><h2>${needsProfile ? "Complete your student profile" : "My profile"}</h2><p>${needsProfile ? "Choose your course and teacher to continue to attendance." : "Manage your profile photo and account details."}</p></div></div>
      ${needsProfile && courses.length === 0 ? `<div class="panel"><div class="empty-state">There are no courses available yet. Please ask the administrator to add course options, then return here.</div></div>` : ""}
      ${needsProfile && teachers.length === 0 ? `<div class="panel"><div class="empty-state">There are no teachers available yet. Please ask the administrator to add teachers, then return here.</div></div>` : ""}
      <section class="panel profile-panel">
        <div class="panel-header"><div><h3 class="panel-title">Profile details</h3><p class="panel-description">${isStudent ? "Choose one course and one teacher from the administrator's lists." : "Set your employee position and choose your work shift. Shift changes apply immediately."}</p>${isEmployee ? `<p class="panel-description"><strong>Company start date:</strong> ${escapeHtml(companyStartDate)}</p>` : ""}</div></div>
        <form id="profile-form" class="profile-form">
          <div class="profile-photo-field">${profile.profilePhotoUrl ? `<img id="profile-photo-preview" class="profile-photo-preview" src="${escapeHtml(profile.profilePhotoUrl)}" alt="Profile photo preview">` : `<div id="profile-photo-preview" class="profile-photo-preview profile-photo-placeholder">${escapeHtml(initials(profile.name))}</div>`}<div class="field"><label for="profile-photo">Profile picture</label><input id="profile-photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp"><span class="field-help">JPG, PNG, or WebP; maximum 2 MB. You can crop the image before saving.</span></div></div>
          ${isStudent
    ? `<div class="field"><label for="course-id">Course</label><select id="course-id" name="courseId" required ${courses.length ? "" : "disabled"}><option value="">Select your course</option>${courses.map((course) => `<option value="${course.id}" ${String(course.id) === String(profile.courseId) ? "selected" : ""}>${escapeHtml(course.name)}</option>`).join("")}</select></div><div class="field"><label for="teacher-id">Teacher</label><select id="teacher-id" name="teacherId" required ${teachers.length ? "" : "disabled"}><option value="">Select your teacher</option>${teachers.map((teacher) => `<option value="${teacher.id}" ${String(teacher.id) === String(profile.teacherId) ? "selected" : ""}>${escapeHtml(teacher.name)}</option>`).join("")}</select></div>`
    : `<div class="field"><label for="position">Position</label><input id="position" name="position" value="${escapeHtml(profile.position || "")}" required minlength="2" maxlength="120" placeholder="e.g. Office Assistant"></div><div class="field"><label for="work-shift">Work shift</label><select id="work-shift" name="workShift" required><option value="day" ${profile.workShift === "day" ? "selected" : ""}>8:00 AM – 5:00 PM</option><option value="late" ${profile.workShift === "late" ? "selected" : ""}>1:00 PM – 10:00 PM</option></select><span class="field-help">This choice controls how your QR scans are recorded.</span></div>`}
          <div id="profile-error" class="form-error" role="alert"></div>
          <button type="submit" class="primary-btn" ${needsProfile && !canCompleteProfile ? "disabled" : ""}>Save profile</button>
        </form>
      </section>
      ${isEmployee ? `<section class="panel section-spacer thirteenth-month-panel">
        <div class="panel-header"><div><h3 class="panel-title">Estimated 13th-month pay</h3><p class="panel-description">${thirteenthMonth ? `${thirteenthMonth.monthsIncluded} month${thirteenthMonth.monthsIncluded === 1 ? "" : "s"} from your company start month through the current month in ${thirteenthMonth.year}.` : "Your estimate is currently unavailable."}</p></div></div>
        ${thirteenthMonth ? `<div class="thirteenth-month-content"><strong class="thirteenth-month-amount">${currencyLabel(thirteenthMonth.estimatedAmount)}</strong><p class="thirteenth-month-note">Basic-pay basis (current monthly salary × ${thirteenthMonth.monthsIncluded} months): ${currencyLabel(thirteenthMonth.basicPayBasis)} ÷ 12. Attendance, absence, and lateness do not affect this estimate. Holiday premiums, overtime, allowances, and other additions are excluded.</p></div>` : `<div class="empty-state" role="alert">${escapeHtml(thirteenthMonthError)}</div>`}
      </section>` : ""}
      <section class="panel profile-password-panel">
        <div class="panel-header"><div><h3 class="panel-title">Change password</h3><p class="panel-description">Confirm your current password before choosing a new one.</p></div></div>
        <form id="profile-password-form" class="profile-form">
          <div class="field"><label for="current-password">Current password</label><input id="current-password" name="currentPassword" type="password" autocomplete="current-password" required></div>
          <div class="field"><label for="new-password">New password</label><input id="new-password" name="password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required></div>
          <div class="field"><label for="confirm-password">Confirm new password</label><input id="confirm-password" name="password_confirmation" type="password" autocomplete="new-password" minlength="8" maxlength="72" required></div>
          <div id="password-error" class="form-error" role="alert"></div>
          <button type="submit" class="primary-btn">Update password</button>
        </form>
      </section>`;
    document.getElementById("profile-photo").addEventListener("change", async (event) => {
      const input = event.currentTarget;
      const file = input.files[0];
      if (!file) return;
      try {
        const croppedFile = await openProfilePhotoCropper(file);
        if (!croppedFile) {
          input.value = "";
          return;
        }
        const transfer = new DataTransfer();
        transfer.items.add(croppedFile);
        input.files = transfer.files;
      } catch (cropError) {
        input.value = "";
        showToast(cropError.message || "Could not crop this profile photo.");
        return;
      }

      const preview = document.getElementById("profile-photo-preview");
      if (profilePhotoPreviewUrl) URL.revokeObjectURL(profilePhotoPreviewUrl);
      profilePhotoPreviewUrl = URL.createObjectURL(input.files[0]);
      if (preview.tagName === "IMG") {
        preview.src = profilePhotoPreviewUrl;
      } else {
        const image = document.createElement("img");
        image.id = "profile-photo-preview";
        image.className = "profile-photo-preview";
        image.alt = "Profile photo preview";
        image.src = profilePhotoPreviewUrl;
        preview.replaceWith(image);
      }
    });
    document.getElementById("profile-form").addEventListener("submit", (event) => saveProfile(event, profile));
    document.getElementById("profile-password-form").addEventListener("submit", saveProfilePassword);
  }

  async function openProfilePhotoCropper(file) {
    const imageUrl = URL.createObjectURL(file);
    const image = new Image();
    try {
      await new Promise((resolve, reject) => {
        image.onload = resolve;
        image.onerror = () => reject(new Error("Could not open this image."));
        image.src = imageUrl;
      });
    } finally {
      URL.revokeObjectURL(imageUrl);
    }

    return new Promise((resolve) => {
      const modal = document.createElement("div");
      modal.className = "photo-crop-modal";
      modal.innerHTML = `
        <section class="photo-crop-dialog" role="dialog" aria-modal="true" aria-labelledby="photo-crop-title">
          <h2 id="photo-crop-title">Crop profile picture</h2>
          <p>Drag the image to reposition it, then adjust the zoom.</p>
          <canvas class="photo-crop-canvas" width="400" height="400" aria-label="Profile photo crop preview"></canvas>
          <label class="photo-crop-zoom" for="photo-crop-zoom">Zoom<input id="photo-crop-zoom" type="range" min="1" max="3" step="0.01" value="1"></label>
          <div class="photo-crop-error" role="alert"></div>
          <div class="photo-crop-actions"><button type="button" class="secondary-btn" data-crop-cancel>Cancel</button><button type="button" class="primary-btn" data-crop-confirm>Use cropped photo</button></div>
        </section>`;
      document.body.append(modal);

      const canvas = modal.querySelector(".photo-crop-canvas");
      const context = canvas.getContext("2d");
      const zoomControl = modal.querySelector("#photo-crop-zoom");
      const error = modal.querySelector(".photo-crop-error");
      const confirmButton = modal.querySelector("[data-crop-confirm]");
      const minimumDimension = Math.min(image.naturalWidth, image.naturalHeight);
      let zoom = 1;
      let cropSize = minimumDimension;
      let cropX = (image.naturalWidth - cropSize) / 2;
      let cropY = (image.naturalHeight - cropSize) / 2;
      let pointerPosition = null;
      let settled = false;

      const clampCropPosition = () => {
        cropSize = minimumDimension / zoom;
        cropX = Math.max(0, Math.min(image.naturalWidth - cropSize, cropX));
        cropY = Math.max(0, Math.min(image.naturalHeight - cropSize, cropY));
      };
      const drawPreview = () => {
        clampCropPosition();
        context.clearRect(0, 0, canvas.width, canvas.height);
        context.drawImage(
          image,
          cropX,
          cropY,
          cropSize,
          cropSize,
          0,
          0,
          canvas.width,
          canvas.height
        );
      };
      const finish = (croppedFile) => {
        if (settled) return;
        settled = true;
        document.removeEventListener("keydown", handleKeydown);
        modal.remove();
        resolve(croppedFile);
      };
      const handleKeydown = (event) => {
        if (event.key === "Escape") finish(null);
      };

      zoomControl.addEventListener("input", () => {
        const previousCropSize = cropSize;
        zoom = Number(zoomControl.value);
        const cropCenterX = cropX + previousCropSize / 2;
        const cropCenterY = cropY + previousCropSize / 2;
        cropSize = minimumDimension / zoom;
        cropX = cropCenterX - cropSize / 2;
        cropY = cropCenterY - cropSize / 2;
        drawPreview();
      });
      canvas.addEventListener("pointerdown", (event) => {
        pointerPosition = { x: event.clientX, y: event.clientY };
        canvas.setPointerCapture(event.pointerId);
      });
      canvas.addEventListener("pointermove", (event) => {
        if (!pointerPosition) return;
        const bounds = canvas.getBoundingClientRect();
        const scale = cropSize / bounds.width;
        cropX -= (event.clientX - pointerPosition.x) * scale;
        cropY -= (event.clientY - pointerPosition.y) * scale;
        pointerPosition = { x: event.clientX, y: event.clientY };
        drawPreview();
      });
      canvas.addEventListener("pointerup", () => { pointerPosition = null; });
      canvas.addEventListener("pointercancel", () => { pointerPosition = null; });
      modal.querySelector("[data-crop-cancel]").addEventListener("click", () => finish(null));
      confirmButton.addEventListener("click", () => {
        canvas.toBlob((blob) => {
          if (!blob) {
            error.textContent = "Could not create the cropped image. Try another photo.";
            return;
          }
          finish(new File([blob], "profile-photo.jpg", { type: "image/jpeg" }));
        }, "image/jpeg", 0.92);
      });
      document.addEventListener("keydown", handleKeydown);
      drawPreview();
      confirmButton.focus();
    });
  }

  async function saveProfile(event, profile) {
    event.preventDefault();
    const form = event.currentTarget;
    const error = document.getElementById("profile-error");
    const button = form.querySelector('button[type="submit"]');
    const body = new FormData(form);
    if (profile.role === "student") {
      body.set("courseId", document.getElementById("course-id").value);
      body.set("teacherId", document.getElementById("teacher-id").value);
    }
    error.textContent = "";
    button.disabled = true;
    try {
      await api("/api/profile", { method: "POST", body });
      const { user } = await api("/api/auth/me");
      if (user.role === "student") setActiveView("overview", user);
      await renderDashboard(user);
      showToast("Profile updated.");
    } catch (requestError) {
      error.textContent = requestError.message || "Could not update your profile.";
      button.disabled = false;
    }
  }

  async function saveProfilePassword(event) {
    event.preventDefault();
    const form = event.currentTarget;
    const error = document.getElementById("password-error");
    const button = form.querySelector('button[type="submit"]');
    error.textContent = "";
    button.disabled = true;
    try {
      const values = new FormData(form);
      const body = Object.fromEntries(values.entries());
      const { message } = await api("/api/profile/password", {
        method: "PUT",
        body: JSON.stringify(body)
      });
      form.reset();
      showToast(message);
    } catch (requestError) {
      error.textContent = requestError.message || "Could not update your password.";
    } finally {
      button.disabled = false;
    }
  }

  async function createCourse(event, user) {
    event.preventDefault();
    const form = event.currentTarget;
    const error = document.getElementById("course-create-error");
    const button = form.querySelector('button[type="submit"]');
    error.textContent = "";
    button.disabled = true;
    try {
      const name = String(new FormData(form).get("name") || "").trim();
      await api("/api/admin/courses", { method: "POST", body: JSON.stringify({ name }) });
      await renderDashboard(user);
      showToast("Course added.");
    } catch (requestError) {
      error.textContent = requestError.message || "Could not add this course.";
      button.disabled = false;
    }
  }

  async function deleteCourse(id, name, user) {
    if (!window.confirm(`Remove "${name}" from available courses? Students who selected it will need to choose again.`)) return;
    try {
      await api(`/api/admin/courses/${encodeURIComponent(id)}`, { method: "DELETE" });
      await renderDashboard(user);
      showToast("Course removed.");
    } catch (error) {
      showToast(error.message || "Could not remove this course.");
    }
  }

  function showToast(message) {
    toast.textContent = message;
    toast.classList.add("show");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove("show"), 2800);
  }

  function formatDate(date, options) {
    if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
      console.error("Invalid date received while rendering attendance data.", date);
      return "Date unavailable";
    }

    return new Intl.DateTimeFormat(undefined, options).format(date);
  }

  function payPeriodLabel(start, end) {
    const dateOptions = { month: "short", day: "numeric", year: "numeric" };
    return `${formatDate(new Date(`${start}T12:00:00`), dateOptions)} – ${formatDate(new Date(`${end}T12:00:00`), dateOptions)}`;
  }

  function formatTime(value) {
    if (!value) return "—";
    return formatDate(new Date(value), { hour: "numeric", minute: "2-digit" });
  }

  function todayKey() {
    return new Date().toISOString().slice(0, 10);
  }

  function localTodayKey() {
    const today = new Date();
    return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, "0")}-${String(today.getDate()).padStart(2, "0")}`;
  }

  function attendanceDateQuery(from, to) {
    const params = new URLSearchParams();
    if (from) params.set("from", from);
    if (to) params.set("to", to);
    const query = params.toString();
    return query ? `?${query}` : "";
  }

  function attendanceDateFilters() {
    return `<div class="attendance-filters">
      <label class="sr-only" for="attendance-from">From date</label><input id="attendance-from" class="search-input date-filter-input" type="date" aria-label="From date">
      <label class="sr-only" for="attendance-to">To date</label><input id="attendance-to" class="search-input date-filter-input" type="date" aria-label="To date">
      <button type="button" class="secondary-btn" id="clear-attendance-dates">Clear dates</button>
    </div>`;
  }

  function attendanceReportControls() {
    return `<div class="attendance-report-controls" aria-label="Printable attendance reports">
      <label class="attendance-report-control">Daily report date<input class="search-input" id="attendance-report-day" type="date" value="${localTodayKey()}"></label>
      <button class="secondary-btn" type="button" data-print-attendance-report="daily">Print daily A4</button>
      <label class="attendance-report-control">Monthly report<input class="search-input" id="attendance-report-month" type="month" value="${currentMonthValue()}"></label>
      <button class="secondary-btn" type="button" data-print-attendance-report="monthly">Print monthly A4</button>
    </div>`;
  }

  function bindAttendanceDateFilters(onChange) {
    const from = document.getElementById("attendance-from");
    const to = document.getElementById("attendance-to");
    const clear = document.getElementById("clear-attendance-dates");

    from.addEventListener("change", () => {
      to.min = from.value;
      onChange();
    });
    to.addEventListener("change", () => {
      from.max = to.value;
      onChange();
    });
    clear.addEventListener("click", () => {
      from.value = "";
      from.max = "";
      to.value = "";
      to.min = "";
      onChange();
    });
  }

  function durationLabel(start, end) {
    if (!start || !end) return "—";
    const minutes = Math.max(0, Math.floor((new Date(end) - new Date(start)) / 60000));
    return minuteLabel(minutes);
  }

  function minuteLabel(minutes) {
    return `${Math.floor(minutes / 60)}h ${String(minutes % 60).padStart(2, "0")}m`;
  }

  function clockInLabel(entry, period = "morning") {
    const time = entry[`${period}ClockIn`];
    if (!time) return "—";
    const isLate = period === "morning"
      ? (entry.morningLate ?? entry.late)
      : period === "afternoon" && entry.afternoonLate;
    return isLate
      ? `<span class="late-time">${formatTime(time)} <span class="late-badge">Late</span></span>`
      : formatTime(time);
  }

  function attendanceStatus(entry) {
    if (entry.complete) return entry.halfDay ? "Half day completed" : "Completed";
    if (entry.activePeriod === "evening") return "Evening in progress";
    if (entry.activePeriod === "afternoon") return "Afternoon in progress";
    if (entry.activePeriod === "morning") return "Morning in progress";
    if (entry.morningClockOut) return "Morning complete";
    if (entry.morningClockIn) return "Morning in progress";
    return "Not started";
  }

  function brand(extraClass) {
    const isDark = document.documentElement.dataset.theme === "dark";
    return `<button type="button" class="brand theme-toggle ${extraClass || ""}" data-theme-toggle aria-label="Switch to ${isDark ? "Daymark light mode" : "Nightmark dark mode"}" aria-pressed="${isDark}"><span class="brand-mark">${isDark ? icon.moon : icon.logo}</span><span class="brand-name">${isDark ? "nightmark" : "daymark"}</span></button>`;
  }

  function renderAuth(mode = "login", message = "", reset = {}) {
    const isRegister = mode === "register";
    const isForgot = mode === "forgot";
    const isReset = mode === "reset";
    const isLogin = !isRegister && !isForgot && !isReset;
    app.innerHTML = `
      <div class="auth-layout">
        <aside class="auth-aside">
          ${brand()}
          <div class="aside-copy">
            <p class="eyebrow">A better rhythm at work</p>
            <h1>Every day,<br>right on time.</h1>
            <p>Simple, thoughtful time tracking for teams that do great work together.</p>
            <div class="feature-list">
              <div class="feature"><span class="feature-icon">✓</span> One-tap clock in and clock out</div>
              <div class="feature"><span class="feature-icon">✓</span> A clear view of your workday</div>
              <div class="feature"><span class="feature-icon">✓</span> Attendance your team can trust</div>
            </div>
          </div>
          <div class="aside-footer">Daymark Workforce · Attendance made human</div>
        </aside>
        <section class="auth-main">
          ${brand("mobile-brand")}
          <div class="auth-card">
            <h2>${isRegister ? "Create your account" : isForgot ? "Reset your password" : isReset ? "Choose a new password" : "Welcome back"}</h2>
            <p class="auth-subtitle">${isRegister ? "Join your team and keep your workday in sync." : isForgot ? "Enter your email and we'll send a password reset link if an account exists." : isReset ? "Choose a new password for your account." : "Sign in to see your workday and attendance."}</p>
            ${isLogin || isRegister ? `<div class="demo-note"><span class="demo-dot"></span><span>Students can register here. Employee accounts are created by an administrator.</span></div>` : ""}
            <form id="auth-form" novalidate>
              ${isRegister ? `<div class="field"><label for="name">Full name</label><input id="name" name="name" autocomplete="name" placeholder="e.g. Alex Morgan" required></div>` : ""}
              ${isReset
    ? `<div class="field"><label for="email">Account email</label><input id="email" type="email" value="${escapeHtml(reset.email || "")}" disabled><input name="email" type="hidden" value="${escapeHtml(reset.email || "")}"><input name="token" type="hidden" value="${escapeHtml(reset.token || "")}"></div>`
    : `<div class="field"><label for="email">${isRegister ? "Student email" : "Email"}</label><input id="email" name="email" type="email" autocomplete="email" placeholder="${isRegister ? "you@school.edu" : "you@company.com"}" required></div>`}
              ${isForgot ? "" : `<div class="field"><label for="password">${isReset ? "New password" : "Password"}</label><input id="password" name="password" type="password" autocomplete="${isRegister || isReset ? "new-password" : "current-password"}" placeholder="${isRegister || isReset ? "At least 8 characters" : "Enter your password"}" minlength="${isRegister || isReset ? "8" : "1"}" required></div>`}
              ${isReset ? `<div class="field"><label for="password-confirmation">Confirm new password</label><input id="password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="8" required></div>` : ""}
              <div class="form-error" id="form-error">${escapeHtml(message)}</div>
              <button class="primary-btn full-width" type="submit">${isRegister ? "Create account" : isForgot ? "Send reset link" : isReset ? "Reset password" : "Sign in"}</button>
            </form>
            ${isRegister || isLogin ? `<p class="auth-switch">${isRegister ? "Already have an account?" : "New to Daymark?"} <button type="button" class="text-btn" id="auth-toggle">${isRegister ? "Sign in" : "Create an account"}</button></p>` : ""}
            ${isLogin ? `<p class="auth-switch"><button type="button" class="text-btn" id="forgot-password">Forgot your password?</button></p>` : ""}
            ${isForgot || isReset ? `<p class="auth-switch"><button type="button" class="text-btn" id="back-to-login">Back to sign in</button></p>` : ""}
            <p class="small-note">Student accounts and attendance are stored on the configured MySQL server. No biometric sensor is connected.</p>
          </div>
        </section>
      </div>`;
    document.getElementById("auth-toggle")?.addEventListener("click", () => renderAuth(isRegister ? "login" : "register"));
    document.getElementById("forgot-password")?.addEventListener("click", () => renderAuth("forgot"));
    document.getElementById("back-to-login")?.addEventListener("click", () => renderAuth("login"));
    document.getElementById("auth-form").addEventListener("submit", (event) => submitAuth(event, mode));
  }

  async function submitAuth(event, mode) {
    event.preventDefault();
    const form = event.currentTarget;
    const values = new FormData(form);
    const registering = mode === "register";
    const payload = { email: String(values.get("email") || "").trim().toLowerCase() };
    if (registering) {
      payload.name = String(values.get("name") || "").trim();
      payload.password = String(values.get("password") || "");
    } else if (mode === "reset") {
      payload.token = String(values.get("token") || "");
      payload.password = String(values.get("password") || "");
      payload.password_confirmation = String(values.get("password_confirmation") || "");
    } else if (mode !== "forgot") {
      payload.password = String(values.get("password") || "");
    }
    const errorEl = document.getElementById("form-error");
    const button = form.querySelector("button[type=submit]");
    errorEl.textContent = "";
    button.disabled = true;
    button.textContent = mode === "forgot" ? "Sending link…" : mode === "reset" ? "Resetting password…" : registering ? "Creating account…" : "Signing in…";

    try {
      const endpoint = mode === "forgot"
        ? "/api/auth/password/email"
        : mode === "reset"
          ? "/api/auth/password/reset"
          : `/api/auth/${registering ? "register" : "login"}`;
      const response = await api(endpoint, {
        method: "POST",
        body: JSON.stringify(payload)
      });
      if (mode === "forgot") {
        renderAuth("login", response.message);
        return;
      }
      if (mode === "reset") {
        history.replaceState(null, "", window.location.pathname);
        renderAuth("login", response.message);
        return;
      }
      const { user } = response;
      setActiveView("overview", user);
      await renderDashboard(user);
      if (registering) showToast("Student account created. Welcome to Daymark.");
    } catch (error) {
      errorEl.textContent = error.message || "Something went wrong. Please try again.";
      button.disabled = false;
      button.textContent = mode === "forgot" ? "Send reset link" : mode === "reset" ? "Reset password" : registering ? "Create account" : "Sign in";
    }
  }

  async function renderDashboard(user) {
    stopKioskAttendanceScanPolling();
    stopScanner();
    const isAdmin = user.role === "admin";
    const availableViews = isAdmin
      ? ["overview", "employees", "students", "teachers", "courses", "attendance", "student-attendance", "payroll", "kiosk", "settings"]
      : user.role === "employee"
        ? ["overview", "history", "salary", "profile"]
        : ["overview", "history", "profile"];
    if (!availableViews.includes(activeView)) activeView = "overview";
    if (!isAdmin && user.role === "student" && (!user.courseId || !user.teacherId)) activeView = "profile";
    sessionStorage.setItem(dashboardViewKey(user), activeView);
    const title = isAdmin ? (activeView === "employees" ? "Employees" : activeView === "students" ? "Students" : activeView === "teachers" ? "Teachers" : activeView === "courses" ? "Courses" : activeView === "attendance" ? "Employee Attendance" : activeView === "student-attendance" ? "Student Attendance" : activeView === "payroll" ? "Payroll" : activeView === "kiosk" ? "Kiosk QR" : activeView === "settings" ? "Payroll settings" : "Overview") : (activeView === "history" ? "My attendance" : activeView === "salary" ? "My salary" : activeView === "profile" ? "My profile" : "My workday");
    app.innerHTML = `
      <div class="dashboard">
        <aside class="sidebar">
          ${brand()}
          <p class="nav-caption">Workspace</p>
          <nav class="nav-list" aria-label="Main navigation">
            ${navButton("overview", isAdmin ? "Overview" : "My workday", icon.dashboard, true, activeView)}
            ${isAdmin ? navButton("employees", "Employees", icon.employees, true, activeView) : ""}
            ${isAdmin ? navButton("students", "Students", icon.employees, true, activeView) : ""}
            ${isAdmin ? navButton("teachers", "Teachers", icon.employees, true, activeView) : ""}
            ${isAdmin ? navButton("courses", "Courses", icon.employees, true, activeView) : ""}
            ${isAdmin ? navButton("attendance", "Employee Attendance", icon.attendance, true, activeView) : navButton("history", "My attendance", icon.attendance, true, activeView)}
            ${isAdmin ? navButton("student-attendance", "Student Attendance", icon.attendance, true, activeView) : ""}
            ${isAdmin ? navButton("payroll", "Payroll", icon.attendance, true, activeView) : ""}
            ${isAdmin ? navButton("kiosk", "Kiosk QR", icon.kiosk, true, activeView) : ""}
            ${isAdmin ? navButton("settings", "Payroll settings", icon.attendance, true, activeView) : ""}
            ${user.role === "employee" ? navButton("salary", "Salary", icon.attendance, true, activeView) : ""}
            ${!isAdmin ? navButton("profile", "My profile", icon.employees, true, activeView) : ""}
          </nav>
          <div class="sidebar-bottom">
            <div class="help-card"><strong>Good work, in good time.</strong><p>Track attendance and review your workday.</p></div>
            <div class="profile-row">${profileAvatar(user)}<div class="profile-meta"><strong>${escapeHtml(user.name)}</strong><span>${escapeHtml(user.email)}</span></div><button class="logout-btn" id="logout" type="button" title="Sign out" aria-label="Sign out">↗</button></div>
          </div>
        </aside>
        <section class="main-area">
          <header class="topbar"><div class="topbar-left"><h1>${title}</h1><span class="topbar-date">${formatDate(new Date(), { weekday: "long", month: "short", day: "numeric", year: "numeric" })}</span></div><div class="topbar-right"><span class="role-chip">${isAdmin ? "Administrator" : user.role === "student" ? "Student" : "Employee"}</span>${profileAvatar(user)}</div></header>
          <main class="content" id="page-content">${dashboardLoadingSkeleton(activeView, user)}</main>
        </section>
      </div>`;
    app.querySelectorAll(".nav-item").forEach((button) => button.addEventListener("click", () => {
      navigateDashboard(user, button.dataset.view);
    }));
    document.getElementById("logout").addEventListener("click", async () => {
      try {
        if (activeKioskId) await closeKiosk();
        await api("/api/auth/logout", { method: "POST" });
        activeView = "overview";
        sessionStorage.removeItem(dashboardViewKey(user));
        renderAuth("login");
      } catch (error) {
        showToast(error.message || "Could not sign out. Please try again.");
      }
    });

    try {
      if (isAdmin) await renderAdminPage(activeView, user);
      else if (activeView === "profile") await renderProfilePage(user);
      else await renderEmployeePage(user, activeView);
    } catch (error) {
      if (error.status === 401) {
        renderAuth("login", "Your session expired. Please sign in again.");
        return;
      }
      document.getElementById("page-content").innerHTML = `<section class="panel"><div class="empty-state">${escapeHtml(error.message || "Could not load this page.")}<br><button type="button" class="text-btn" id="retry">Try again</button></div></section>`;
      document.getElementById("retry").addEventListener("click", () => renderDashboard(user));
    }
  }

  async function navigateDashboard(user, nextView) {
    try {
      if (activeKioskId) await closeKiosk();
      setActiveView(nextView, user);
      await renderDashboard(user);
    } catch (error) {
      showToast(error.message || "Could not close the kiosk.");
    }
  }

  function navButton(view, label, symbol, visible, selected) {
    if (!visible) return "";
    return `<button type="button" class="nav-item ${selected === view ? "active" : ""}" data-view="${view}"><span class="nav-icon">${symbol}</span>${label}</button>`;
  }

  async function renderAdminPage(view, user) {
    const page = document.getElementById("page-content");
    page.innerHTML = dashboardLoadingSkeleton(view, user);
    if (view === "payroll") {
      await renderAdminPayrollPage(page);
      return;
    }
    if (view === "settings") {
      const { settings } = await api("/api/admin/attendance/settings");
      page.innerHTML = `
        <div class="page-heading"><div><h2>Attendance and payroll settings</h2><p>Set session start times, late cutoffs, and default payroll rates for new employees.</p></div></div>
        <section class="panel">
          <div class="panel-header"><div><h3 class="panel-title">Attendance and payroll settings</h3><p class="panel-description">Early scans are still counted as Morning In. Afternoon and Evening In start at the configured times. Employees can have individual daily rates set in the employee directory.</p></div></div>
          <form id="attendance-settings-form" class="course-create-form">
            <div class="field"><label for="morning-start-time">Morning time-in starts</label><input id="morning-start-time" name="morningStartTime" type="time" required value="${escapeHtml(settings.morningStartTime)}"></div>
            <div class="field"><label for="afternoon-start-time">Afternoon time-in starts</label><input id="afternoon-start-time" name="afternoonStartTime" type="time" required value="${escapeHtml(settings.afternoonStartTime)}"></div>
            <div class="field"><label for="evening-start-time">Evening time-in starts</label><input id="evening-start-time" name="eveningStartTime" type="time" required value="${escapeHtml(settings.eveningStartTime)}"></div>
            <div class="field"><label for="morning-late-time">Morning late time</label><input id="morning-late-time" name="morningLateTime" type="time" required value="${escapeHtml(settings.morningLateTime)}"></div>
            <div class="field"><label for="afternoon-late-time">Afternoon late time</label><input id="afternoon-late-time" name="afternoonLateTime" type="time" required value="${escapeHtml(settings.afternoonLateTime)}"></div>
            <div class="field"><label for="daily-rate">Default daily rate for new employees (PHP)</label><input id="daily-rate" name="dailyRate" type="number" min="0" max="99999999.99" step="0.01" required value="${escapeHtml(settings.dailyRate)}"></div>
            <div class="field"><label for="deduction-per-minute">Deduction per late minute (PHP)</label><input id="deduction-per-minute" name="deductionPerMinute" type="number" min="0" max="99999999.99" step="0.01" required value="${escapeHtml(settings.deductionPerMinute)}"></div>
            <div id="attendance-settings-error" class="form-error" role="alert"></div>
            <button class="primary-btn" type="submit">Save settings</button>
          </form>
        </section>`;
      document.getElementById("attendance-settings-form").addEventListener("submit", saveAttendanceSettings);
      return;
    }
    if (view === "kiosk") {
      activeKioskId = crypto.randomUUID();
      const institutionName = "FELICES TECHNOLOGICAL TRAINING CENTER, INC.";
      const wavingInstitutionName = Array.from(institutionName, (character, index) =>
        `<span aria-hidden="true" style="animation-delay:${index * 55}ms">${character === " " ? "&nbsp;" : escapeHtml(character)}</span>`
      ).join("");
      page.innerHTML = `
        <div class="page-heading"><div><h2>Workplace attendance QR code</h2><p>Generate one reusable code for time-in and time-out. Session periods use the start times configured in Attendance Settings. An afternoon session closed at 6:00 PM or later is recorded as evening time-out.</p></div><button type="button" class="secondary-btn" id="close-kiosk">Close kiosk and deactivate codes</button></div>
        <section class="panel kiosk-code-card">
          <div class="panel-header"><div><h3 class="panel-title" id="kiosk-qr-title">Attendance QR code</h3><p class="panel-description" id="kiosk-qr-description">Generate the code once; users can scan it for each time-in and time-out.</p></div></div>
          <div class="kiosk-qr-display" id="kiosk-qr-display">
            <div class="kiosk-qr-display-header"><div class="kiosk-qr-display-copy"><h2 class="kiosk-institution-name" aria-label="${institutionName}">${wavingInstitutionName}</h2><h3 id="kiosk-qr-scan-label">Scan to clock in or out</h3></div><button type="button" class="secondary-btn kiosk-fullscreen-button" id="kiosk-qr-fullscreen" aria-label="Enter full screen" title="Enter full screen"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 3H3v5m13-5h5v5M3 16v5h5m13-5v5h-5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button></div>
            <div class="kiosk-christmas-decor" aria-hidden="true">
              <img class="kiosk-christmas-wallpaper" src="/christmas-kiosk.gif?v=3" alt="">
              <span class="kiosk-christmas-background-item kiosk-christmas-background-tree kiosk-christmas-tree-small">🎄</span>
              <span class="kiosk-christmas-background-item kiosk-christmas-background-tree kiosk-christmas-tree-medium">🎄</span>
              <span class="kiosk-christmas-background-item kiosk-christmas-background-tree kiosk-christmas-tree-large">🎄</span>
              <span class="kiosk-christmas-background-item kiosk-christmas-background-tree kiosk-christmas-tree-tiny">🎄</span>
              <span class="kiosk-christmas-background-item kiosk-christmas-gift kiosk-christmas-gift-left">🎁</span>
              <span class="kiosk-christmas-background-item kiosk-christmas-gift kiosk-christmas-gift-right">🎁</span>
              <span class="kiosk-christmas-background-item kiosk-christmas-gift kiosk-christmas-gift-bottom">🎁</span>
              <span class="kiosk-christmas-corner kiosk-christmas-santa">🎅</span>
              <span class="kiosk-christmas-corner kiosk-christmas-tree">🎄</span>
              <span class="kiosk-christmas-snow"></span>
            </div>
            <div class="kiosk-qr-stage">
              <div class="kiosk-qr-instructions" aria-hidden="true"><span>SCAN ME</span><span class="kiosk-qr-arrow">↓</span></div>
              <div class="kiosk-qr"><canvas id="kiosk-qr-canvas" aria-label="Attendance QR code"></canvas><div id="kiosk-qr-placeholder" class="qr-loading">Generate the attendance QR code to display it here.</div></div>
              <aside class="kiosk-live-scan" id="kiosk-live-scan">
                <div class="kiosk-live-scan-heading"><span class="kiosk-live-indicator"></span><span>LIVE ATTENDANCE SCAN</span></div>
                <div class="kiosk-live-scan-content" id="kiosk-live-scan-content" aria-live="polite">
                  <div class="kiosk-live-scan-empty"><strong>Ready to scan</strong><span>Student or employee name and photo will appear here.</span></div>
                </div>
                <div class="kiosk-live-scan-status" id="kiosk-live-scan-status">Connecting to live attendance…</div>
              </aside>
              <div class="kiosk-tesda-clock">
                <aside class="kiosk-qr-tesda"><img src="/tesda-logo.webp" alt="TESDA"><span>TESDA</span></aside>
                <time id="kiosk-live-clock" class="kiosk-live-clock" aria-label="Current kiosk time" aria-live="off"></time>
              </div>
            </div>
          </div>
          <div class="kiosk-code-action"><span id="kiosk-qr-status" class="scanner-status">No code displayed</span><div class="kiosk-qr-actions"><button type="button" class="primary-btn" data-generate-qr="auto">Generate attendance QR</button></div></div>
        </section>
        <p class="small-note kiosk-security-note">The generated QR code stays active with no time limit until you close this kiosk page or generate a replacement. Display it only inside your workplace. Anyone with a photo of the active QR may use it.</p>`;
      page.querySelectorAll("[data-generate-qr]").forEach((button) => {
        button.addEventListener("click", () => generateKioskQr(button.dataset.generateQr));
      });
      const qrDisplay = document.getElementById("kiosk-qr-display");
      const fullscreenButton = document.getElementById("kiosk-qr-fullscreen");
      startKioskClock();
      startKioskAttendanceScanPolling(activeKioskId);
      if (typeof qrDisplay.requestFullscreen !== "function") {
        fullscreenButton.disabled = true;
        fullscreenButton.title = "Full screen is not supported in this browser.";
      } else {
        fullscreenButton.addEventListener("click", async () => {
          try {
            if (document.fullscreenElement === qrDisplay) {
              await document.exitFullscreen();
            } else {
              await qrDisplay.requestFullscreen();
            }
          } catch (error) {
            showToast(error.message || "Could not change the QR code display mode.");
          }
        });
      }
      document.getElementById("close-kiosk").addEventListener("click", async () => {
        try {
          await closeKiosk();
          setActiveView("overview", user);
          await renderDashboard(user);
          showToast("Kiosk closed. Both QR codes have been deactivated.");
        } catch (error) {
          showToast(error.message || "Could not close the kiosk.");
        }
      });
      return;
    }
    if (view === "courses") {
      const { courses } = await api("/api/courses");
      page.innerHTML = `
        <div class="page-heading"><div><h2>Available courses</h2><p>Manage the courses students can choose in their profile.</p></div><span class="date-pill">${courses.length} ${courses.length === 1 ? "course" : "courses"}</span></div>
        <section class="panel course-admin-panel">
          <div class="panel-header"><div><h3 class="panel-title">Add a course</h3><p class="panel-description">Students can choose from these courses only.</p></div></div>
          <form id="create-course-form" class="course-create-form"><div class="field"><label for="course-name">Course name</label><input id="course-name" name="name" required minlength="2" maxlength="120" placeholder="e.g. Bachelor of Science in Information Technology"></div><div id="course-create-error" class="form-error" role="alert"></div><button class="primary-btn" type="submit">Add course</button></form>
        </section>
        <section class="panel">
          <div class="panel-header"><div><h3 class="panel-title">Course options</h3><p class="panel-description">Removing a course clears it from students who selected it.</p></div></div>
          ${courses.length ? `<div class="course-list">${courses.map((course) => `<div class="course-row"><span>${escapeHtml(course.name)}</span><button type="button" class="text-btn course-delete" data-course-id="${course.id}" data-course-name="${escapeHtml(course.name)}">Remove</button></div>`).join("")}</div>` : `<div class="empty-state">No courses added yet.</div>`}
        </section>`;
      document.getElementById("create-course-form").addEventListener("submit", (event) => createCourse(event, user));
      page.querySelectorAll("[data-course-id]").forEach((button) => {
        button.addEventListener("click", () => deleteCourse(button.dataset.courseId, button.dataset.courseName, user));
      });
      return;
    }
    if (view === "teachers") {
      const { teachers } = await api("/api/teachers");
      page.innerHTML = `
        <div class="page-heading"><div><h2>Available teachers</h2><p>Manage the teachers students can select in their profile.</p></div><span class="date-pill">${teachers.length} ${teachers.length === 1 ? "teacher" : "teachers"}</span></div>
        <section class="panel course-admin-panel">
          <div class="panel-header"><div><h3 class="panel-title">Add a teacher</h3><p class="panel-description">Add each available teacher once.</p></div></div>
          <form id="create-teacher-form" class="course-create-form"><div class="field"><label for="teacher-name">Teacher name</label><input id="teacher-name" name="name" required minlength="2" maxlength="120" placeholder="e.g. Alex Reyes"></div><div id="teacher-create-error" class="form-error" role="alert"></div><button class="primary-btn" type="submit">Add teacher</button></form>
        </section>
        <section class="panel">
          <div class="panel-header"><div><h3 class="panel-title">Teacher options</h3><p class="panel-description">Removing a teacher clears the assignment from their students.</p></div></div>
          ${teachers.length ? `<div class="course-list">${teachers.map((teacher) => `<div class="course-row"><span>${escapeHtml(teacher.name)}</span><button type="button" class="text-btn teacher-delete" data-teacher-id="${teacher.id}" data-teacher-name="${escapeHtml(teacher.name)}">Remove</button></div>`).join("")}</div>` : `<div class="empty-state">No teachers added yet.</div>`}
        </section>`;
      document.getElementById("create-teacher-form").addEventListener("submit", (event) => createTeacher(event, user));
      page.querySelectorAll("[data-teacher-id]").forEach((button) => {
        button.addEventListener("click", () => deleteTeacher(button.dataset.teacherId, button.dataset.teacherName, user));
      });
      return;
    }
    if (view === "students") {
      const [{ teachers }, { students }] = await Promise.all([
        api("/api/teachers"),
        api("/api/admin/students")
      ]);
      page.innerHTML = `
        <div class="page-heading"><div><h2>Student information</h2><p>Review student profiles and filter the list by assigned teacher.</p></div><span class="date-pill" id="student-count">${students.length} ${students.length === 1 ? "student" : "students"}</span></div>
        <section class="panel">
          <div class="panel-header"><div><h3 class="panel-title">Students</h3><p class="panel-description">Every student record shows the assigned teacher, or “Not selected” if the profile is incomplete.</p></div><div class="field"><label for="student-teacher-filter">Filter by teacher</label><select id="student-teacher-filter" class="select-input"><option value="">All teachers</option>${teachers.map((teacher) => `<option value="${teacher.id}">${escapeHtml(teacher.name)}</option>`).join("")}</select></div></div>
          <div id="student-table">${studentRows(students)}</div>
        </section>`;
      document.getElementById("student-teacher-filter").addEventListener("change", async (event) => {
        const filter = event.currentTarget;
        filter.disabled = true;
        try {
          const query = filter.value ? `?teacherId=${encodeURIComponent(filter.value)}` : "";
          const { students: filteredStudents } = await api(`/api/admin/students${query}`);
          document.getElementById("student-table").innerHTML = studentRows(filteredStudents);
          const count = document.getElementById("student-count");
          count.textContent = `${filteredStudents.length} ${filteredStudents.length === 1 ? "student" : "students"}`;
        } catch (error) {
          showToast(error.message || "Could not filter students.");
        } finally {
          filter.disabled = false;
        }
      });
      return;
    }
    if (view === "employees") {
      const [{ employees }, overview, { settings }] = await Promise.all([
        api("/api/admin/employees"),
        api("/api/admin/overview"),
        api("/api/admin/attendance/settings")
      ]);
      page.innerHTML = `
        <div class="page-heading"><div><h2>Your team</h2><p>Employee accounts managed by your organization.</p></div><span class="date-pill">${employees.length} ${employees.length === 1 ? "employee" : "employees"}</span></div>
        ${createEmployeeForm(settings.dailyRate)}
        ${employeeTable(employees, overview.entries)}
        <p class="small-note">Students can register themselves. Only administrators can create employee accounts.</p>`;
      document.getElementById("create-employee-form").addEventListener("submit", (event) => createEmployeeAccount(event, user));
      document.getElementById("employee-table").addEventListener("change", async (event) => {
        const control = event.target;
        if (!(control instanceof HTMLSelectElement || control instanceof HTMLInputElement)) return;
        if (!control.matches("[data-day-off-employee], [data-daily-rate-employee], [data-monthly-salary-employee], [data-employee-position]")) return;
        const isDailyRate = control.matches("[data-daily-rate-employee]");
        const isMonthlySalary = control.matches("[data-monthly-salary-employee]");
        const isPosition = control.matches("[data-employee-position]");
        const employeeId = isDailyRate
          ? control.dataset.dailyRateEmployee
          : isMonthlySalary
            ? control.dataset.monthlySalaryEmployee
            : isPosition ? control.dataset.employeePosition : control.dataset.dayOffEmployee;
        const employee = employees.find((person) => String(person.id) === employeeId);
        if (!employee) return;
        const previousValue = isDailyRate
          ? employee.dailyRate
          : isMonthlySalary
            ? employee.monthlySalary
            : isPosition ? (employee.position || "") : (employee.dayOffWeekday == null ? "" : String(employee.dayOffWeekday));
        control.disabled = true;
        try {
          const response = await api(
            `/api/admin/employees/${employee.id}/${isPosition || isDailyRate || isMonthlySalary ? "payroll" : "schedule"}`,
            {
            method: "PUT",
              body: JSON.stringify(isDailyRate
                ? { dailyRate: control.value }
                : isMonthlySalary
                  ? { monthlySalary: control.value }
                  : isPosition ? { position: control.value } : { dayOffWeekday: control.value })
            }
          );
          if (isDailyRate) {
            employee.dailyRate = response.employee.dailyRate;
            control.value = employee.dailyRate;
            showToast(`${employee.name}'s daily rate saved.`);
          } else if (isMonthlySalary) {
            employee.monthlySalary = response.employee.monthlySalary;
            control.value = employee.monthlySalary;
            showToast(`${employee.name}'s fixed monthly salary saved.`);
          } else if (isPosition) {
            employee.position = response.employee.position;
            control.value = employee.position;
            showToast(`${employee.name}'s position saved.`);
          } else {
            employee.dayOffWeekday = Number(control.value);
            showToast(`Weekly day off set to ${weekdays[employee.dayOffWeekday - 1]}.`);
          }
        } catch (error) {
          control.value = previousValue;
          showToast(error.message || `Could not save ${employee.name}'s ${isDailyRate ? "daily rate" : isMonthlySalary ? "fixed monthly salary" : isPosition ? "position" : "weekly day off"}.`);
        } finally {
          control.disabled = false;
        }
      });
      bindSearch("employee-search", () => employeeRows(employees, overview.entries));
      return;
    }
    if (view === "attendance" || view === "student-attendance") {
      const isStudentAttendance = view === "student-attendance";
      const attendanceRole = isStudentAttendance ? "student" : "employee";
      const attendanceGroupLabel = isStudentAttendance ? "Student" : "Employee";
      const [attendanceData, employeeData] = await Promise.all([
        api(`/api/admin/attendance?role=${attendanceRole}`),
        isStudentAttendance ? Promise.resolve({ employees: [] }) : api("/api/admin/employees")
      ]);
      const { entries, totalAttendanceDays, pagination } = attendanceData;
      const { employees } = employeeData;
      page.innerHTML = `
        <div class="page-heading"><div><h2>${attendanceGroupLabel} attendance records</h2><p>Review ${attendanceGroupLabel.toLowerCase()} clock-in and clock-out times.</p></div><span class="date-pill" id="attendance-record-count">${attendanceTotalLabel(totalAttendanceDays)}</span></div>
        <section class="panel">
          <details class="manual-attendance-details">
            <summary>${isStudentAttendance ? "Edit student attendance" : "Add attendance manually"}</summary>
            <p class="panel-description">${isStudentAttendance
              ? "Select Edit beside a student's record to correct its times. New student attendance must still be recorded at the kiosk."
              : "For the 1:00 PM–10:00 PM shift, Afternoon Out also fills Evening In with the same time. For the 8:00 AM–5:00 PM shift, the 5:00 PM time-out ends the shift. Use Clear to remove an individual time when editing."}</p>
            <form id="manual-attendance-form" class="manual-attendance-form">
              ${isStudentAttendance
                ? `<input type="hidden" name="studentId">`
                : `<div class="field"><label for="manual-attendance-employee">Employee</label><select id="manual-attendance-employee" name="employeeId" required>${employees.map((employee) => `<option value="${employee.id}" data-work-shift="${escapeHtml(employee.workShift || "day")}">${escapeHtml(employee.name)} · ${escapeHtml(employee.email)}</option>`).join("")}</select></div>`}
              <div class="field"><label for="manual-attendance-date">Attendance date</label><input id="manual-attendance-date" name="date" type="date" required></div>
              <div class="field"><label for="manual-morning-in">Morning time in</label><div class="attendance-time-input"><input id="manual-morning-in" name="morningIn" type="time"><button class="text-btn attendance-time-clear" type="button" data-clear-attendance-time="morningIn" hidden>Clear</button></div></div>
              <div class="field"><label for="manual-morning-out">Morning time out</label><div class="attendance-time-input"><input id="manual-morning-out" name="morningOut" type="time"><button class="text-btn attendance-time-clear" type="button" data-clear-attendance-time="morningOut" hidden>Clear</button></div></div>
              <div class="field"><label for="manual-afternoon-in">Afternoon time in</label><div class="attendance-time-input"><input id="manual-afternoon-in" name="afternoonIn" type="time"><button class="text-btn attendance-time-clear" type="button" data-clear-attendance-time="afternoonIn" hidden>Clear</button></div></div>
              <div class="field"><label for="manual-afternoon-out">Afternoon time out</label><div class="attendance-time-input"><input id="manual-afternoon-out" name="afternoonOut" type="time"><button class="text-btn attendance-time-clear" type="button" data-clear-attendance-time="afternoonOut" hidden>Clear</button></div></div>
              <div class="field"><label for="manual-evening-in">Evening time in</label><div class="attendance-time-input"><input id="manual-evening-in" name="eveningIn" type="time"><button class="text-btn attendance-time-clear" type="button" data-clear-attendance-time="eveningIn" hidden>Clear</button></div></div>
              <div class="field"><label for="manual-evening-out">Evening time out</label><div class="attendance-time-input"><input id="manual-evening-out" name="eveningOut" type="time"><button class="text-btn attendance-time-clear" type="button" data-clear-attendance-time="eveningOut" hidden>Clear</button></div></div>
              <div class="manual-attendance-submit"><div id="manual-attendance-error" class="form-error" role="alert"></div><button class="primary-btn" type="submit" ${isStudentAttendance || !employees.length ? "disabled" : ""}>${isStudentAttendance ? "Select a student record" : "Save attendance"}</button><button id="cancel-attendance-edit" class="text-btn" type="button" hidden>Cancel edit</button></div>
            </form>
          </details>
          <div class="panel-header"><div><h3 class="panel-title">All ${attendanceGroupLabel.toLowerCase()} attendance</h3><p class="panel-description">Filter by a date range or search by name or email address.</p></div></div>
          ${attendanceDateFilters()}
          ${attendanceReportControls()}
          <div class="panel-tools"><input id="attendance-search" class="search-input" type="search" maxlength="254" placeholder="Search attendance…" aria-label="Search attendance"></div>
          <div id="attendance-table">${attendanceTable(entries, "", attendanceGroupLabel)}</div>
          <div id="attendance-pagination" aria-live="polite">${attendancePagination(pagination)}</div>
        </section>
        ${isStudentAttendance ? "" : `<p class="small-note">Times are displayed in this device's local time zone. Manually entered times use the configured work-schedule time zone.</p>`}
        <div id="attendance-print-area" class="attendance-print-area" hidden></div>`;
      let displayedEntries = entries;
      let displayedPagination = pagination;
      let requestId = 0;
      const filterAttendance = async (targetPage = 1) => {
        const currentRequestId = ++requestId;
        try {
          const params = new URLSearchParams({ role: attendanceRole, page: String(targetPage) });
          const from = document.getElementById("attendance-from").value;
          const to = document.getElementById("attendance-to").value;
          const search = document.getElementById("attendance-search").value.trim();
          if (from) params.set("from", from);
          if (to) params.set("to", to);
          if (search) params.set("search", search);
          const filteredData = await api(`/api/admin/attendance?${params.toString()}`);
          if (currentRequestId !== requestId) return;
          displayedEntries = filteredData.entries;
          displayedPagination = filteredData.pagination;
          document.getElementById("attendance-record-count").textContent = attendanceTotalLabel(filteredData.totalAttendanceDays);
          document.getElementById("attendance-table").innerHTML = attendanceTable(
            displayedEntries,
            "",
            attendanceGroupLabel,
            true,
            from || to || search ? "No records match your filters." : "No attendance has been recorded yet."
          );
          document.getElementById("attendance-pagination").innerHTML = attendancePagination(displayedPagination);
        } catch (error) {
          if (currentRequestId === requestId) showToast(error.message || "Could not filter attendance.");
        }
      };
      bindAttendanceDateFilters(() => filterAttendance(1));
      const attendancePrintButtons = [...page.querySelectorAll("[data-print-attendance-report]")];
      attendancePrintButtons.forEach((button) => {
        button.addEventListener("click", async () => {
          const reportType = button.dataset.printAttendanceReport;
          const isDailyReport = reportType === "daily";
          const selectedPeriod = document.getElementById(
            isDailyReport ? "attendance-report-day" : "attendance-report-month"
          ).value;
          if (!selectedPeriod) {
            showToast(`Choose a ${isDailyReport ? "date" : "month"} before printing.`);
            return;
          }

          let from = selectedPeriod;
          let to = selectedPeriod;
          if (!isDailyReport) {
            const [year, month] = selectedPeriod.split("-").map(Number);
            const lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate();
            from = `${selectedPeriod}-01`;
            to = `${selectedPeriod}-${String(lastDay).padStart(2, "0")}`;
          }

          const originalLabels = attendancePrintButtons.map((printButton) => printButton.textContent);
          attendancePrintButtons.forEach((printButton, index) => {
            printButton.disabled = true;
            if (printButton === button) printButton.textContent = "Preparing report…";
            printButton.dataset.originalLabel = originalLabels[index];
          });
          try {
            const employeeSearch = isDailyReport
              ? ""
              : document.getElementById("attendance-search").value.trim();
            const reportEntries = await fetchAttendanceReportEntries(attendanceRole, from, to, employeeSearch);
            printContent(
              "attendance-print-area",
              "printing-attendance",
              attendanceReportMarkup(reportEntries, {
                from,
                to,
                groupLabel: attendanceGroupLabel,
                isDailyReport,
              })
            );
          } catch (error) {
            showToast(error.message || "Could not prepare the attendance report.");
          } finally {
            attendancePrintButtons.forEach((printButton) => {
              printButton.disabled = false;
              printButton.textContent = printButton.dataset.originalLabel;
              delete printButton.dataset.originalLabel;
            });
          }
        });
      });
      document.getElementById("attendance-pagination").addEventListener("click", (event) => {
        if (!(event.target instanceof Element)) return;
        const pageButton = event.target.closest("[data-attendance-page]");
        if (!pageButton || pageButton.hasAttribute("disabled")) return;
        const targetPage = Number(pageButton.dataset.attendancePage);
        if (Number.isInteger(targetPage) && targetPage >= 1 && targetPage <= displayedPagination.lastPage) {
          filterAttendance(targetPage);
        }
      });
      let editingAttendanceId = null;
      const clearedAttendanceTimes = new Set();
      const attendanceForm = document.getElementById("manual-attendance-form");
      const attendanceDetails = document.querySelector(".manual-attendance-details");
      const attendanceSubmitButton = attendanceForm.querySelector('button[type="submit"]');
      const cancelAttendanceEdit = document.getElementById("cancel-attendance-edit");
      const attendanceTimeClearButtons = attendanceForm.querySelectorAll("[data-clear-attendance-time]");
      const attendanceEmployeeSelect = attendanceForm.elements.namedItem("employeeId");
      const afternoonOutInput = attendanceForm.elements.namedItem("afternoonOut");
      const eveningInInput = attendanceForm.elements.namedItem("eveningIn");
      let autoEveningInValue = "";
      const syncAutoEveningIn = () => {
        const afternoonOutValue = afternoonOutInput.value;
        const isLateShift = attendanceEmployeeSelect?.selectedOptions[0]?.dataset.workShift === "late";
        if (isLateShift && afternoonOutValue) {
          eveningInInput.value = afternoonOutValue;
          autoEveningInValue = afternoonOutValue;
        } else if (eveningInInput.value === autoEveningInValue) {
          eveningInInput.value = "";
          autoEveningInValue = "";
        }
      };
      const clearAttendanceEdit = () => {
        editingAttendanceId = null;
        attendanceForm.reset();
        clearedAttendanceTimes.clear();
        autoEveningInValue = "";
        attendanceTimeClearButtons.forEach((button) => {
          button.hidden = true;
        });
        attendanceSubmitButton.disabled = isStudentAttendance || !employees.length;
        attendanceSubmitButton.textContent = isStudentAttendance ? "Select a student record" : "Save attendance";
        cancelAttendanceEdit.hidden = true;
      };
      attendanceForm.addEventListener("submit", (event) => {
        createManualAttendance(event, async () => {
          clearAttendanceEdit();
          attendanceDetails.open = false;
          await filterAttendance(1);
        }, editingAttendanceId, clearedAttendanceTimes);
      });
      cancelAttendanceEdit.addEventListener("click", clearAttendanceEdit);
      if (attendanceEmployeeSelect) {
        afternoonOutInput.addEventListener("input", syncAutoEveningIn);
        attendanceEmployeeSelect.addEventListener("change", syncAutoEveningIn);
        eveningInInput.addEventListener("input", () => {
          if (eveningInInput.value !== autoEveningInValue) {
            autoEveningInValue = "";
          }
        });
      }
      attendanceForm.addEventListener("click", (event) => {
        if (!(event.target instanceof Element)) return;
        const clearButton = event.target.closest("[data-clear-attendance-time]");
        if (!clearButton) return;
        const timeName = clearButton.dataset.clearAttendanceTime;
        const timeInput = attendanceForm.elements.namedItem(timeName);
        const previousValue = timeInput.value;
        clearedAttendanceTimes.add(timeName);
        timeInput.value = "";
        if (timeName === "eveningIn") {
          autoEveningInValue = "";
        } else if (timeName === "afternoonOut" && eveningInInput.value === previousValue) {
          eveningInInput.value = "";
          autoEveningInValue = "";
          clearedAttendanceTimes.add("eveningIn");
        }
      });
      attendanceForm.querySelectorAll('input[type="time"]').forEach((timeInput) => {
        timeInput.addEventListener("input", () => {
          if (timeInput.value) {
            clearedAttendanceTimes.delete(timeInput.name);
          }
        });
      });
      document.getElementById("attendance-table").addEventListener("click", (event) => {
        if (!(event.target instanceof Element)) return;
        const editButton = event.target.closest("[data-edit-attendance]");
        if (!editButton) return;
        const entry = displayedEntries.find((item) => String(item.id) === editButton.dataset.editAttendance);
        if (!entry) return;

        editingAttendanceId = entry.id;
        clearedAttendanceTimes.clear();
        if (isStudentAttendance) {
          attendanceForm.elements.namedItem("studentId").value = String(entry.userId);
        } else {
          attendanceEmployeeSelect.value = String(entry.userId);
        }
        attendanceForm.elements.namedItem("date").value = entry.date;
        attendanceForm.elements.namedItem("morningIn").value = entry.morningClockIn?.slice(11, 16) || "";
        attendanceForm.elements.namedItem("morningOut").value = entry.morningClockOut?.slice(11, 16) || "";
        attendanceForm.elements.namedItem("afternoonIn").value = entry.afternoonClockIn?.slice(11, 16) || "";
        attendanceForm.elements.namedItem("afternoonOut").value = entry.afternoonClockOut?.slice(11, 16) || "";
        eveningInInput.value = entry.eveningClockIn?.slice(11, 16) || "";
        autoEveningInValue = !isStudentAttendance
          && eveningInInput.value === attendanceForm.elements.namedItem("afternoonOut").value
          ? eveningInInput.value
          : "";
        attendanceForm.elements.namedItem("eveningOut").value = entry.eveningClockOut?.slice(11, 16) || "";
        attendanceTimeClearButtons.forEach((button) => {
          button.hidden = false;
        });
        attendanceSubmitButton.disabled = false;
        attendanceSubmitButton.textContent = "Update attendance";
        cancelAttendanceEdit.hidden = false;
        attendanceDetails.open = true;
        attendanceForm.scrollIntoView({ behavior: "smooth", block: "center" });
      });
      let searchTimeout = null;
      document.getElementById("attendance-search").addEventListener("input", () => {
        window.clearTimeout(searchTimeout);
        searchTimeout = window.setTimeout(() => filterAttendance(1), 250);
      });
      return;
    }

    const { employeeCount, entries } = await api("/api/admin/overview");
    const activeCount = entries.filter((entry) => entry.active).length;
    const presentCount = new Set(entries.map((entry) => entry.userId)).size;
    page.innerHTML = `
      <div class="page-heading"><div><h2>Good ${greeting()}, ${escapeHtml(firstName(user.name))}</h2><p>Here's what's happening with your team today.</p></div><span class="date-pill">${formatDate(new Date(), { month: "short", day: "numeric", year: "numeric" })}</span></div>
      <div class="stats-grid">
        ${statCard("Total employees", employeeCount, "♙", "Registered team members")}
        ${statCard("Clocked in now", activeCount, "◷", "Currently working")}
        ${statCard("Present today", presentCount, "✓", "Employees with a clock-in")}
        ${statCard("Attendance entries", entries.length, "▤", "Sessions recorded today")}
      </div>
      <section class="panel">
        <div class="panel-header"><div><h3 class="panel-title">Today's attendance</h3><p class="panel-description">Live view of your team's workday.</p></div><button type="button" class="secondary-btn" id="view-all">View all records</button></div>
        ${attendanceTable(entries, "")}
      </section>`;
    document.getElementById("view-all").addEventListener("click", () => {
      setActiveView("attendance", user);
      renderDashboard(user);
    });
  }

  function greeting() {
    const hour = new Date().getHours();
    return hour < 12 ? "morning" : hour < 18 ? "afternoon" : "evening";
  }

  async function saveAttendanceSettings(event) {
    event.preventDefault();
    const form = event.currentTarget;
    const error = document.getElementById("attendance-settings-error");
    const button = form.querySelector('button[type="submit"]');
    const values = new FormData(form);
    error.textContent = "";
    button.disabled = true;
    try {
      await api("/api/admin/attendance/settings", {
        method: "PUT",
        body: JSON.stringify({
          morningStartTime: values.get("morningStartTime"),
          afternoonStartTime: values.get("afternoonStartTime"),
          eveningStartTime: values.get("eveningStartTime"),
          morningLateTime: values.get("morningLateTime"),
          afternoonLateTime: values.get("afternoonLateTime"),
          dailyRate: values.get("dailyRate"),
          deductionPerMinute: values.get("deductionPerMinute")
        })
      });
      showToast("Attendance and payroll settings saved.");
    } catch (requestError) {
      error.textContent = requestError.message || "Could not save attendance settings.";
    } finally {
      button.disabled = false;
    }
  }

  function firstName(name) {
    return String(name || "").trim().split(/\s+/)[0] || "there";
  }

  function statCard(label, value, symbol, foot) {
    return `<div class="stat-card"><div class="stat-top"><span>${label}</span><span class="stat-symbol">${symbol}</span></div><strong class="stat-value">${value}</strong><div class="stat-foot">${foot}</div></div>`;
  }

  function employeeTable(employees, entries) {
    return `<section class="panel">
      <div class="panel-header"><div><h3 class="panel-title">Employee directory</h3><p class="panel-description">Account and latest attendance status.</p></div><div class="panel-tools"><input id="employee-search" class="search-input" type="search" placeholder="Search employees…" aria-label="Search employees"></div></div>
      <div id="employee-table">${employeeRows(employees, entries, "")}</div>
    </section>`;
  }

  function createEmployeeForm(defaultDailyRate) {
    return `<section class="panel create-employee-panel">
      <div class="panel-header"><div><h3 class="panel-title">Create employee account</h3><p class="panel-description">Choose an initial password and share the sign-in details securely with the employee.</p></div></div>
      <form id="create-employee-form" class="employee-create-form">
        <div class="field"><label for="employee-name">Full name</label><input id="employee-name" name="name" autocomplete="name" required minlength="2" maxlength="120"></div>
        <div class="field"><label for="employee-email">Work email</label><input id="employee-email" name="email" type="email" autocomplete="email" required maxlength="254"></div>
        <div class="field"><label for="employee-position">Position</label><input id="employee-position" name="position" required minlength="2" maxlength="120"></div>
        <div class="field"><label for="employee-day-off">Weekly day off</label><select id="employee-day-off" name="dayOffWeekday" required>${weeklyDayOffOptions(null, true)}</select></div>
        <div class="field"><label for="employee-monthly-salary">Fixed monthly salary (PHP)</label><input id="employee-monthly-salary" name="monthlySalary" type="number" min="0" max="99999999.99" step="0.01" required></div>
        <div class="field"><label for="employee-daily-rate">Daily rate for absence deductions (PHP)</label><input id="employee-daily-rate" name="dailyRate" type="number" min="0" max="99999999.99" step="0.01" required value="${escapeHtml(defaultDailyRate)}"></div>
        <div class="field"><label for="employee-password">Initial password</label><input id="employee-password" name="password" type="password" autocomplete="new-password" required minlength="8" maxlength="72"></div>
        <div class="employee-create-submit"><div id="employee-create-error" class="form-error" role="alert"></div><button class="primary-btn" type="submit">Create employee</button></div>
      </form>
    </section>`;
  }

  async function createEmployeeAccount(event, user) {
    event.preventDefault();
    const form = event.currentTarget;
    const errorEl = document.getElementById("employee-create-error");
    const button = form.querySelector('button[type="submit"]');
    const values = new FormData(form);
    errorEl.textContent = "";
    button.disabled = true;
    button.textContent = "Creating account…";
    try {
      await api("/api/admin/employees", {
        method: "POST",
        body: JSON.stringify({
          name: String(values.get("name") || "").trim(),
          email: String(values.get("email") || "").trim().toLowerCase(),
          position: String(values.get("position") || "").trim(),
          dayOffWeekday: values.get("dayOffWeekday"),
          monthlySalary: values.get("monthlySalary"),
          dailyRate: values.get("dailyRate"),
          password: String(values.get("password") || "")
        })
      });
      await renderDashboard(user);
      showToast("Employee account created.");
    } catch (error) {
      errorEl.textContent = error.message || "Could not create the employee account.";
      button.disabled = false;
      button.textContent = "Create employee";
    }
  }

  async function createManualAttendance(event, onSaved, attendanceId = null, clearedTimeFields = new Set()) {
    event.preventDefault();
    const form = event.currentTarget;
    const errorEl = document.getElementById("manual-attendance-error");
    const button = form.querySelector('button[type="submit"]');
    const values = new FormData(form);
    const payload = {
      date: values.get("date")
    };
    const timeFields = ["morningIn", "morningOut", "afternoonIn", "afternoonOut", "eveningIn", "eveningOut"];
    timeFields.forEach((field) => {
      const value = values.get(field);
      if (attendanceId === null || value) {
        payload[field] = value || null;
      } else if (clearedTimeFields.has(field)) {
        payload[field] = null;
      }
    });
    if (attendanceId === null || values.get("employeeId") !== null) {
      payload.employeeId = values.get("employeeId");
    } else {
      payload.studentId = values.get("studentId");
    }
    errorEl.textContent = "";
    button.disabled = true;
    button.textContent = "Saving attendance…";
    let saved = false;
    try {
      await api(
        attendanceId === null
          ? "/api/admin/attendance/manual"
          : `/api/admin/attendance/${encodeURIComponent(attendanceId)}`,
        {
        method: attendanceId === null ? "POST" : "PUT",
        body: JSON.stringify(payload)
        }
      );
      saved = true;
      form.reset();
      await onSaved();
      showToast(attendanceId === null ? "Attendance recorded." : "Attendance updated.");
    } catch (error) {
      errorEl.textContent = error.message || "Could not record attendance.";
    } finally {
      button.disabled = false;
      if (!saved) {
        button.textContent = attendanceId === null ? "Save attendance" : "Update attendance";
      }
    }
  }

  function employeeRows(employees, entries, query) {
    const matching = employees.filter((person) => `${person.name} ${person.email}`.toLowerCase().includes(query.toLowerCase()));
    if (!matching.length) return `<div class="empty-state">${employees.length ? "No employees match your search." : "No employees have registered yet."}</div>`;
    return `<div class="table-wrap"><table><thead><tr><th>Employee</th><th>Position</th><th>Joined</th><th>Fixed monthly salary</th><th>Daily rate for absence</th><th>Weekly day off</th><th>Today's first in</th><th>Today's last out</th><th>Status</th></tr></thead><tbody>${matching.map((person) => {
      const ownToday = entries.filter((entry) => entry.userId === person.id).sort((a, b) => (a.morningClockIn || a.afternoonClockIn || a.eveningClockIn || "").localeCompare(b.morningClockIn || b.afternoonClockIn || b.eveningClockIn || ""));
      const today = ownToday[0];
      const active = ownToday.some((entry) => entry.active);
      const firstClockInPeriod = today?.morningClockIn ? "morning" : today?.afternoonClockIn ? "afternoon" : "evening";
      return `<tr><td><div class="person-cell">${profileAvatar(person)}<div><strong>${escapeHtml(person.name)}</strong><span>${escapeHtml(person.email)}</span></div></div></td><td><input class="employee-position-input" data-employee-position="${person.id}" type="text" minlength="2" maxlength="120" required value="${escapeHtml(person.position || "")}" aria-label="Position for ${escapeHtml(person.name)}"></td><td>${formatDate(new Date(person.createdAt), { month: "short", day: "numeric", year: "numeric" })}</td><td><input class="employee-rate-input" data-monthly-salary-employee="${person.id}" type="number" min="0" max="99999999.99" step="0.01" value="${escapeHtml(person.monthlySalary)}" aria-label="Fixed monthly salary for ${escapeHtml(person.name)}"></td><td><input class="employee-rate-input" data-daily-rate-employee="${person.id}" type="number" min="0" max="99999999.99" step="0.01" value="${escapeHtml(person.dailyRate)}" aria-label="Absence deduction daily rate for ${escapeHtml(person.name)}"></td><td><select class="select-input" data-day-off-employee="${person.id}" aria-label="Weekly day off for ${escapeHtml(person.name)}">${weeklyDayOffOptions(person.dayOffWeekday, true)}</select></td><td>${today ? clockInLabel(today, firstClockInPeriod) : "—"}</td><td>${today ? formatTime(today.eveningClockOut || today.afternoonClockOut || today.morningClockOut) : "—"}</td><td><span class="status ${active || today?.complete ? "in" : "out"}">${active ? `Clocked in (${today.activePeriod})` : today ? attendanceStatus(today) : "Not started"}</span></td></tr>`;
    }).join("")}</tbody></table></div>`;
  }

  function weeklyDayOffOptions(selectedWeekday, includePlaceholder = false) {
    const placeholder = includePlaceholder
      ? `<option value="" disabled ${selectedWeekday == null ? "selected" : ""}>Choose day off</option>`
      : "";
    return `${placeholder}${weekdays.map((weekday, index) => `<option value="${index + 1}" ${Number(selectedWeekday) === index + 1 ? "selected" : ""}>${weekday}</option>`).join("")}`;
  }

  function bindSearch(inputId, renderRows) {
    const input = document.getElementById(inputId);
    input.addEventListener("input", () => {
      document.getElementById("employee-table").innerHTML = renderRows(input.value);
    });
  }

  function attendanceTable(entries, query, personLabel = "Employee", allowEdit = true, emptyMessage = "") {
    const rows = matchingAttendanceEntries(entries, query);
    if (!rows.length) {
      const message = emptyMessage || (entries.length ? "No records match your search." : "No attendance has been recorded yet.");
      return `<div class="empty-state">${escapeHtml(message)}</div>`;
    }
    return `<div class="table-wrap"><table><thead><tr><th>${escapeHtml(personLabel)}</th><th>Date</th><th>Morning in</th><th>Morning out</th><th>Afternoon in</th><th>Afternoon out</th><th>Evening in</th><th>Evening out</th><th>Total hours</th><th>Overtime</th><th>Status</th>${allowEdit ? "<th>Actions</th>" : ""}</tr></thead><tbody>${rows.map((entry) => {
      const status = attendanceStatus(entry);
      return `<tr><td><div class="person-cell">${profileAvatar(entry)}<div><strong>${escapeHtml(entry.name)}</strong><span>${escapeHtml(entry.email)}</span></div></div></td><td>${formatDate(new Date(`${entry.date}T12:00:00`), { month: "short", day: "numeric", year: "numeric" })}</td><td>${clockInLabel(entry)}</td><td>${formatTime(entry.morningClockOut)}</td><td>${clockInLabel(entry, "afternoon")}</td><td>${formatTime(entry.afternoonClockOut)}</td><td>${formatTime(entry.eveningClockIn)}</td><td>${formatTime(entry.eveningClockOut)}</td><td>${Number.isFinite(entry.workedMinutes) ? minuteLabel(entry.workedMinutes) : "—"}</td><td>${entry.overtimeMinutes ? minuteLabel(entry.overtimeMinutes) : "—"}</td><td><span class="status ${entry.complete || entry.active ? "in" : "out"}">${status}</span></td>${allowEdit ? `<td><button class="text-btn" type="button" data-edit-attendance="${entry.id}">Edit</button></td>` : ""}</tr>`;
    }).join("")}</tbody></table></div>`;
  }

  async function fetchAttendanceReportEntries(role, from, to, search = "") {
    const params = new URLSearchParams({
      role,
      from,
      to,
      page: "1",
      perPage: "500",
    });
    if (search) params.set("search", search);
    const firstPage = await api(`/api/admin/attendance?${params.toString()}`);
    const entries = [...firstPage.entries];

    for (let pageNumber = 2; pageNumber <= firstPage.pagination.lastPage; pageNumber += 1) {
      params.set("page", String(pageNumber));
      const page = await api(`/api/admin/attendance?${params.toString()}`);
      entries.push(...page.entries);
    }

    return entries;
  }

  function attendanceReportMarkup(entries, { from, to, groupLabel, isDailyReport }) {
    const sortedEntries = [...entries].sort((first, second) =>
      first.date.localeCompare(second.date) || first.name.localeCompare(second.name)
    );
    const periodLabel = isDailyReport
      ? formatDate(new Date(`${from}T12:00:00`), { month: "long", day: "numeric", year: "numeric" })
      : payPeriodLabel(from, to);
    const rows = sortedEntries.length
      ? sortedEntries.map((entry) => `
          <tr>
            <td>${escapeHtml(entry.name)}</td>
            <td>${formatDate(new Date(`${entry.date}T12:00:00`), { month: "short", day: "numeric", year: "numeric" })}</td>
            <td>${formatTime(entry.morningClockIn)}</td>
            <td>${formatTime(entry.morningClockOut)}</td>
            <td>${formatTime(entry.afternoonClockIn)}</td>
            <td>${formatTime(entry.afternoonClockOut)}</td>
            <td>${formatTime(entry.eveningClockIn)}</td>
            <td>${formatTime(entry.eveningClockOut)}</td>
          </tr>`).join("")
      : `<tr><td class="attendance-print-empty" colspan="8">No attendance records were found for this period.</td></tr>`;

    return `<article class="attendance-print-report">
      <header class="attendance-print-header">
        <div><span class="attendance-print-brand">DAYMARK</span><h1>${escapeHtml(groupLabel)} ${isDailyReport ? "Daily" : "Monthly"} Attendance Register</h1><p>${escapeHtml(periodLabel)}</p></div>
      </header>
      <table>
        <thead><tr><th>Name</th><th>Date</th><th>Morning In</th><th>Morning Out</th><th>Afternoon In</th><th>Afternoon Out</th><th>Evening In</th><th>Evening Out</th></tr></thead>
        <tbody>${rows}</tbody>
      </table>
    </article>`;
  }

  function attendancePagination(pagination) {
    if (pagination.lastPage <= 1) return "";
    let pages;
    if (pagination.lastPage <= 7) {
      pages = Array.from({ length: pagination.lastPage }, (_, index) => index + 1);
    } else if (pagination.currentPage <= 4) {
      pages = [1, 2, 3, 4, 5, "ellipsis", pagination.lastPage];
    } else if (pagination.currentPage >= pagination.lastPage - 3) {
      pages = [1, "ellipsis", pagination.lastPage - 4, pagination.lastPage - 3, pagination.lastPage - 2, pagination.lastPage - 1, pagination.lastPage];
    } else {
      pages = [1, "ellipsis", pagination.currentPage - 1, pagination.currentPage, pagination.currentPage + 1, "ellipsis", pagination.lastPage];
    }

    const pageButtons = pages.map((pageNumber) => {
      if (pageNumber === "ellipsis") return `<span class="attendance-page-ellipsis" aria-hidden="true">&hellip;</span>`;
      if (pageNumber === pagination.currentPage) {
        return `<span class="attendance-page-button is-active" aria-current="page">${pageNumber}</span>`;
      }
      return `<button class="attendance-page-button" type="button" data-attendance-page="${pageNumber}" aria-label="Page ${pageNumber}">${pageNumber}</button>`;
    }).join("");

    return `<div class="attendance-pagination"><nav class="attendance-pagination-actions" aria-label="Attendance pages"><button class="attendance-page-direction" type="button" data-attendance-page="${pagination.currentPage - 1}" aria-label="Previous page" ${pagination.currentPage <= 1 ? "disabled" : ""}>Previous</button>${pageButtons}<button class="attendance-page-direction" type="button" data-attendance-page="${pagination.currentPage + 1}" aria-label="Next page" ${pagination.currentPage >= pagination.lastPage ? "disabled" : ""}>Next</button></nav></div>`;
  }

  function matchingAttendanceEntries(entries, query) {
    const normalizedQuery = query.toLowerCase();
    return [...entries]
      .sort((a, b) => (b.morningClockIn || b.afternoonClockIn || "").localeCompare(a.morningClockIn || a.afternoonClockIn || ""))
      .filter((entry) => `${entry.name} ${entry.email}`.toLowerCase().includes(normalizedQuery));
  }

  function attendanceTotalLabel(total) {
    return `Total attendance: ${total} ${total === 1 ? "day" : "days"}`;
  }

  function attendanceDayLabel(days) {
    const count = Number(days);
    const formattedCount = Number.isInteger(count) ? String(count) : count.toFixed(1);
    return `${formattedCount} ${count === 1 ? "day" : "days"}`;
  }

  function currentMonthValue() {
    const today = new Date();
    return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, "0")}`;
  }

  function currencyLabel(amount) {
    return new Intl.NumberFormat("en-PH", { style: "currency", currency: "PHP" }).format(Number(amount) || 0);
  }

  async function renderAdminPayrollPage(page) {
    const month = currentMonthValue();
    page.innerHTML = `
      <div class="page-heading"><div><h2>Monthly payroll</h2><p>Payroll is for the calendar month and is paid on the last day of the month. Absence deductions count scheduled workdays from the 2nd through yesterday; today is not counted.</p></div><div class="field salary-month-field"><label for="admin-payroll-month">Month</label><input id="admin-payroll-month" type="month" value="${month}"></div></div>
      <div id="admin-payroll-report" aria-live="polite"></div>`;
    const monthInput = document.getElementById("admin-payroll-month");
    const reportContainer = document.getElementById("admin-payroll-report");
    let requestId = 0;
    let activePayroll = null;
    const loadPayroll = async () => {
      const currentRequestId = ++requestId;
      reportContainer.innerHTML = `<section class="panel"><div class="empty-state">Loading payroll…</div></section>`;
      try {
        const payroll = await api(`/api/admin/payroll?month=${encodeURIComponent(monthInput.value)}`);
        if (currentRequestId === requestId) {
          activePayroll = payroll;
          reportContainer.innerHTML = adminPayrollReport(payroll);
          const searchInput = document.getElementById("admin-payroll-search");
          searchInput.addEventListener("input", () => {
            document.getElementById("admin-payroll-table").innerHTML = adminPayrollTable(payroll.employees, payroll.month, searchInput.value);
          });
        }
      } catch (error) {
        if (currentRequestId === requestId) {
          reportContainer.innerHTML = `<section class="panel"><div class="empty-state">${escapeHtml(error.message || "Could not load payroll.")}</div></section>`;
        }
      }
    };
    reportContainer.addEventListener("submit", (event) => {
      if (!(event.target instanceof HTMLFormElement) || !event.target.matches("[data-monthly-payroll-form]")) return;
      saveMonthlyPayrollItems(event, loadPayroll);
    });
    reportContainer.addEventListener("click", (event) => {
      if (!(event.target instanceof Element)) return;
      const printButton = event.target.closest("[data-print-payslip]");
      if (!printButton || !activePayroll) return;
      const employee = activePayroll.employees.find((item) => String(item.id) === printButton.dataset.printPayslip);
      if (employee) printPayslip(payslipMarkup(employee, employee.summary));
    });
    monthInput.addEventListener("change", loadPayroll);
    await loadPayroll();
  }

  function adminPayrollReport(payroll) {
    const summary = payroll.summary;
    const monthLabel = formatDate(new Date(`${payroll.month}-01T12:00:00`), { month: "long", year: "numeric" });

    return `
      <div class="page-heading salary-month-heading"><div><h3>${escapeHtml(monthLabel)} payroll summary</h3><p>Pay period: ${escapeHtml(payPeriodLabel(payroll.periodStart, payroll.periodEnd))}. Payday is the last day of the month.</p><p>Fixed monthly salary is adjusted for absences and lateness, then combined with monthly additions and deductions.</p><p>${currencyLabel(summary.regularHolidayPay)} in automatic regular-holiday premiums is included in gross payroll.</p></div></div>
      <div class="stats-grid admin-payroll-stats">
        ${statCard("Employees", summary.employeeCount, "♙", "On payroll")}
        ${statCard("Attendance day equivalents", attendanceDayLabel(summary.attendanceDays), "▤", "Half-day attendance counts as 0.5")}
        ${statCard("Absent days", summary.absentDays, "!", "Scheduled days without attendance")}
        ${statCard("Gross payroll", currencyLabel(summary.grossPay), "₱", "Fixed salary after absence and lateness")}
        ${statCard("Estimated 13th-month total", currencyLabel(summary.thirteenthMonthTotal), "₱", `All employees · ${summary.thirteenthMonthYear}`)}
        ${statCard("Total deductions", currencyLabel(summary.totalDeductions), "-", "All attendance and payroll deductions")}
        ${statCard("Estimated net payroll", currencyLabel(summary.netPayroll), "₱", "Payday is month-end")}
      </div>
      ${summary.employeesMissingDayOff ? `<p class="small-note">${summary.employeesMissingDayOff} employee${summary.employeesMissingDayOff === 1 ? " has" : "s have"} no weekly day off set, so ${summary.employeesMissingDayOff === 1 ? "their" : "their"} absences are not included.</p>` : ""}
      <section class="panel section-spacer">
        <div class="panel-header"><div><h3 class="panel-title">Employee salary details</h3><p class="panel-description">Select a month to view attendance days, absences, late deductions, estimated salary, and each employee’s ${summary.thirteenthMonthYear} 13th-month estimate.</p></div><div class="panel-tools"><input id="admin-payroll-search" class="search-input" type="search" placeholder="Search employees…" aria-label="Search payroll employees"></div></div>
        <div id="admin-payroll-table">${adminPayrollTable(payroll.employees, payroll.month, "")}</div>
      </section>
      <div id="payslip-print-area" class="payslip-print-area" hidden></div>`;
  }

  function adminPayrollTable(employees, month, query) {
    const matching = employees.filter((employee) => `${employee.name} ${employee.email}`.toLowerCase().includes(query.toLowerCase()));
    if (!matching.length) {
      return `<div class="empty-state">${employees.length ? "No employees match your search." : "No employees are available for payroll."}</div>`;
    }

    return `<div class="table-wrap"><table><thead><tr><th>Employee</th><th>Position</th><th>Fixed monthly salary</th><th>Daily absence rate</th><th>Attendance</th><th>Absent</th><th>Late</th><th>Late deductions</th><th>Estimated net</th><th>13th-month estimate (${matching[0].thirteenthMonth.year})</th><th>Payslip</th><th>Monthly details</th></tr></thead><tbody>${matching.map((employee) => `
      <tr>
        <td><div class="person-cell">${profileAvatar(employee)}<div><strong>${escapeHtml(employee.name)}</strong><span>${escapeHtml(employee.email)}</span></div></div></td>
        <td>${escapeHtml(employee.position || "Not set")}</td>
        <td>${currencyLabel(employee.summary.monthlySalary)}</td>
        <td>${currencyLabel(employee.summary.dailyRate)}</td>
        <td>${attendanceDayLabel(employee.summary.attendanceDays)}</td>
        <td>${employee.summary.absentDays ?? "Not set"}</td>
        <td>${minuteLabel(employee.summary.lateMinutes)}</td>
        <td>${currencyLabel(employee.summary.latenessDeduction)}</td>
        <td><strong>${currencyLabel(employee.summary.netSalary)}</strong></td>
        <td><strong>${currencyLabel(employee.thirteenthMonth.estimatedAmount)}</strong></td>
        <td><button class="secondary-btn" type="button" data-print-payslip="${employee.id}">Payslip</button></td>
        <td><details class="payroll-details"><summary>Edit payroll</summary>${adminEmployeePayrollDetails(employee, month)}</details></td>
      </tr>`).join("")}</tbody></table></div>`;
  }

  function adminEmployeePayrollDetails(employee, month) {
    const absentDates = employee.summary.absentDates.length
      ? employee.summary.absentDates.map((date) => formatDate(new Date(`${date}T12:00:00`), { month: "short", day: "numeric" })).join(", ")
      : "None";
    const dayRows = employee.days.length
      ? `<div class="table-wrap"><table><thead><tr><th>Date</th><th>Regular holiday</th><th>Day type</th><th>Hours worked</th><th>Late</th><th>Basic pay</th><th>Holiday premium</th><th>Late deduction</th><th>Net pay</th></tr></thead><tbody>${employee.days.map((day) => `
          <tr><td>${formatDate(new Date(`${day.date}T12:00:00`), { month: "short", day: "numeric", year: "numeric" })}</td>
          <td>${escapeHtml(day.holidayName || "—")}</td><td>${day.attendanceType === "half-day" ? "Half day" : "Full day"}</td><td>${minuteLabel(day.workedMinutes)}</td><td>${day.lateMinutes ? minuteLabel(day.lateMinutes) : "—"}</td>
          <td>${currencyLabel(day.basePay)}</td><td>${currencyLabel(day.regularHolidayPay)}</td><td>${currencyLabel(day.latenessDeduction)}</td><td>${currencyLabel(day.netPay)}</td></tr>`).join("")}</tbody></table></div>`
      : `<div class="empty-state">No attendance recorded for this employee in the selected month.</div>`;

    const payrollFields = [
      ["overtimeHours", "Overtime hours", employee.summary.overtimeHours, "0.01"],
      ["overtimePay", "Overtime pay", employee.summary.overtimePay],
      ["holidayPay", "Holiday pay", employee.summary.holidayPay],
      ["nightDifferentialPay", "Night differential pay", employee.summary.nightDifferentialPay],
      ["sss", "SSS", employee.summary.sss],
      ["philhealth", "PhilHealth", employee.summary.philhealth],
      ["hdmf", "HDMF / Pag-IBIG", employee.summary.hdmf],
      ["loan", "Loan", employee.summary.loan],
      ["withholdingTax", "Withholding tax", employee.summary.withholdingTax],
      ["otherDeduction", "Other deduction", employee.summary.otherDeduction]
    ];
    const payrollForm = `<form class="payroll-input-form" data-monthly-payroll-form="${employee.id}">
      <h4>Monthly payroll details · ${escapeHtml(month)}</h4>
      <p class="panel-description">Enter the monthly amounts. Overtime, manual holiday pay, and night-differential pay are entered manually; regular-holiday premiums are calculated from attendance.</p>
      <div class="payroll-input-grid">${payrollFields.map(([key, label, value, step = "0.01"]) => `<div class="field"><label for="payroll-${employee.id}-${key}">${label} (${key === "overtimeHours" ? "hours" : "PHP"})</label><input id="payroll-${employee.id}-${key}" name="${key}" type="number" min="0" max="${key === "overtimeHours" ? "99999.99" : "99999999.99"}" step="${step}" required value="${escapeHtml(value)}"></div>`).join("")}</div>
      <div class="payroll-form-submit"><div class="form-error" data-payroll-error role="alert"></div><button class="primary-btn" type="submit">Save monthly details</button></div>
    </form>
    <p><strong>Attendance-adjusted gross:</strong> ${currencyLabel(employee.summary.grossPay)} · <strong>Regular-holiday premium:</strong> ${currencyLabel(employee.summary.regularHolidayPay)} · <strong>Absent deduction:</strong> ${currencyLabel(employee.summary.absentDeduction)} · <strong>Late deduction:</strong> ${currencyLabel(employee.summary.latenessDeduction)}</p>
    <p><strong>Absent dates:</strong> ${escapeHtml(absentDates)}</p>${dayRows}`;

    return `<div class="payroll-detail-content">${payrollForm}</div>`;
  }

  async function saveMonthlyPayrollItems(event, onSaved) {
    event.preventDefault();
    const form = event.currentTarget;
    const employeeId = form.dataset.monthlyPayrollForm;
    const error = form.querySelector("[data-payroll-error]");
    const button = form.querySelector('button[type="submit"]');
    const values = Object.fromEntries(new FormData(form).entries());
    error.textContent = "";
    button.disabled = true;
    try {
      await api(`/api/admin/employees/${encodeURIComponent(employeeId)}/payroll-items`, {
        method: "PUT",
        body: JSON.stringify({ month: document.getElementById("admin-payroll-month").value, ...values })
      });
      await onSaved();
      showToast("Monthly payroll details saved.");
    } catch (requestError) {
      error.textContent = requestError.message || "Could not save monthly payroll details.";
      button.disabled = false;
    }
  }

  function payslipMarkup(employee, summary) {
    const periodDate = new Date(`${summary.periodStart}T12:00:00`);
    const period = `${formatDate(periodDate, { month: "long" })}-${String(periodDate.getFullYear()).slice(-2)}`;
    const amount = (value) => `PHP ${new Intl.NumberFormat("en-PH", {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2
    }).format(Number(value) || 0)}`;
    const attendanceDays = Number(summary.attendanceDays || 0);
    const earningRows = [
      ["Basic Rate", amount(summary.dailyRate)],
      ["Days Worked", Number.isInteger(attendanceDays) ? String(attendanceDays) : attendanceDays.toFixed(1)],
      ["OT Hours", Number(summary.overtimeHours || 0).toFixed(2)],
      ["OT Pay", amount(summary.overtimePay)],
      ["Holiday Pay", amount(summary.holidayPay)],
      ["Regular Holiday Premium", amount(summary.regularHolidayPay)],
      ["ND Pay", amount(summary.nightDifferentialPay)],
      ["Absent (Less)", amount(summary.absentDeduction)],
      ["Late (Less)", amount(summary.latenessDeduction)]
    ];
    const deductionRows = [
      ["SSS", amount(summary.sss)],
      ["Philhealth", amount(summary.philhealth)],
      ["HDMF", amount(summary.hdmf)],
      ["Loan", amount(summary.loan)],
      ["Withholding Tax", amount(summary.withholdingTax)],
      ["Other Deduction", amount(summary.otherDeduction)]
    ];

    return `<article class="payslip">
      <header class="payslip-header"><div class="payslip-logo" aria-hidden="true"></div><h1>PAYSLIP</h1></header>
      <div class="payslip-identity"><div><span>EMPLOYEE NAME: <strong>${escapeHtml(employee.name)}</strong></span><span>POSITION: <strong>${escapeHtml(employee.position || "Not set")}</strong></span></div><div class="payslip-period"><span>PERIOD COVERED:</span><strong>${escapeHtml(period)}</strong></div></div>
      <div class="payslip-column-head"><strong>EARNINGS</strong><strong>DEDUCTIONS</strong></div>
      <div class="payslip-columns">
        <div class="payslip-column"><table>${earningRows.map(([label, value]) => `<tr><td>${label}</td><td>${value}</td></tr>`).join("")}<tr class="payslip-total"><td>GROSS PAY:</td><td>${amount(summary.grossPay)}</td></tr></table></div>
        <div class="payslip-column"><table>${deductionRows.map(([label, value]) => `<tr><td>${label}:</td><td>${value}</td></tr>`).join("")}<tr class="payslip-total"><td>TOTAL DEDUCTION:</td><td>${amount(summary.totalDeductions)}</td></tr></table></div>
      </div>
      <footer class="payslip-net"><strong>NET PAY</strong><strong>${amount(summary.netSalary)}</strong></footer>
    </article>`;
  }

  function printContent(areaId, bodyClass, markup) {
    const printArea = document.getElementById(areaId);
    if (!printArea) return;
    const originalParent = printArea.parentElement;
    const originalNextSibling = printArea.nextSibling;
    const printStyles = document.createElement("style");
    printStyles.textContent = `@media print {
      @page { size: A4 landscape; margin: 10mm; }
      body.${bodyClass} > :not(#${areaId}) { display: none !important; }
      body.${bodyClass} > #${areaId} { display: block !important; padding: 0 !important; background: #fff !important; }
      ${bodyClass === "printing-attendance" ? `
        body.${bodyClass} .attendance-print-report { color: #111; font: 8pt Arial, sans-serif; }
        body.${bodyClass} .attendance-print-header { margin-bottom: 10px; }
        body.${bodyClass} .attendance-print-brand { color: #3156c6; font-size: 9pt; font-weight: 700; letter-spacing: 1px; }
        body.${bodyClass} .attendance-print-header h1 { margin: 3px 0; font-size: 16pt; }
        body.${bodyClass} .attendance-print-header p { margin: 0 0 10px; color: #555; }
        body.${bodyClass} .attendance-print-report table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        body.${bodyClass} .attendance-print-report th,
        body.${bodyClass} .attendance-print-report td { padding: 5px 4px; border: 1px solid #999; text-align: left; vertical-align: top; }
        body.${bodyClass} .attendance-print-report th { background: #e8ecf2 !important; font-weight: 700; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        body.${bodyClass} .attendance-print-report th:first-child { width: 24%; }
        body.${bodyClass} .attendance-print-report th:nth-child(2) { width: 11%; }
        body.${bodyClass} .attendance-print-report th:nth-child(n+3) { width: 10.83%; white-space: nowrap; }
        body.${bodyClass} .attendance-print-report td:nth-child(n+2) { white-space: nowrap; }
        body.${bodyClass} .attendance-print-report tbody tr { break-inside: avoid; page-break-inside: avoid; }
        body.${bodyClass} .attendance-print-report thead { display: table-header-group; }
        body.${bodyClass} .attendance-print-empty { padding: 18px !important; text-align: center !important; }
      ` : ""}
    }`;
    printArea.innerHTML = markup;
    printArea.hidden = false;
    document.body.append(printArea);
    document.body.classList.add(bodyClass);
    document.head.append(printStyles);
    window.addEventListener("afterprint", () => {
      document.body.classList.remove(bodyClass);
      printArea.hidden = true;
      printStyles.remove();
      if (originalParent?.isConnected) {
        originalParent.insertBefore(
          printArea,
          originalNextSibling?.parentNode === originalParent ? originalNextSibling : null
        );
      }
    }, { once: true });
    window.print();
  }

  function printPayslip(markup) {
    printContent("payslip-print-area", "printing-payslip", markup);
  }

  async function renderEmployeeSalaryPage(page, user) {
    const month = currentMonthValue();
    page.innerHTML = `
      <div class="page-heading"><div><h2>My monthly salary</h2><p>Estimated salary for the selected calendar month. Payday is the last day of each month; absence deductions count scheduled workdays from the 2nd through yesterday.</p></div><div class="field salary-month-field"><label for="salary-month">Month</label><input id="salary-month" type="month" value="${month}"></div></div>
      <div id="salary-summary" aria-live="polite"></div>`;
    const monthInput = document.getElementById("salary-month");
    let requestId = 0;
    const loadSalary = async () => {
      const currentRequestId = ++requestId;
      const summary = document.getElementById("salary-summary");
      summary.innerHTML = `<section class="panel"><div class="empty-state">Calculating salary…</div></section>`;
      try {
        const salary = await api(`/api/attendance/salary?month=${encodeURIComponent(monthInput.value)}`);
        if (currentRequestId === requestId) {
          summary.innerHTML = salarySummary(salary, user);
          summary.querySelector("[data-print-my-payslip]")?.addEventListener("click", () => {
            printPayslip(payslipMarkup(
              { name: salary.employeeName, position: salary.position },
              salary.summary
            ));
          });
        }
      } catch (error) {
        if (currentRequestId === requestId) {
          summary.innerHTML = `<section class="panel"><div class="empty-state">${escapeHtml(error.message || "Could not calculate salary.")}</div></section>`;
        }
      }
    };
    monthInput.addEventListener("change", loadSalary);
    await loadSalary();
  }

  function salarySummary(salary, user) {
    const summary = salary.summary;
    const thirteenthMonth = salary.thirteenthMonth;
    const monthLabel = formatDate(new Date(`${salary.month}-01T12:00:00`), { month: "long", year: "numeric" });
    const absenceNote = summary.absentDays === null
      ? "Ask your administrator to set your weekly day off before absences can be counted."
      : summary.absentDates.length
        ? `Absent dates: ${summary.absentDates.map((date) => formatDate(new Date(`${date}T12:00:00`), { month: "short", day: "numeric" })).join(", ")}.`
        : "No absences on completed scheduled workdays.";
    const dayRows = salary.days.length
      ? `<div class="table-wrap"><table><thead><tr><th>Date</th><th>Regular holiday</th><th>Day type</th><th>Hours worked</th><th>Late</th><th>Basic pay</th><th>Holiday premium</th><th>Late deduction</th><th>Net pay</th></tr></thead><tbody>${salary.days.map((day) => `
          <tr><td>${formatDate(new Date(`${day.date}T12:00:00`), { month: "short", day: "numeric", year: "numeric" })}</td>
          <td>${escapeHtml(day.holidayName || "—")}</td><td>${day.attendanceType === "half-day" ? "Half day" : "Full day"}</td><td>${minuteLabel(day.workedMinutes)}</td><td>${day.lateMinutes ? minuteLabel(day.lateMinutes) : "—"}</td>
          <td>${currencyLabel(day.basePay)}</td><td>${currencyLabel(day.regularHolidayPay)}</td><td>${currencyLabel(day.latenessDeduction)}</td><td>${currencyLabel(day.netPay)}</td></tr>`).join("")}</tbody></table></div>`
      : `<div class="empty-state">No attendance recorded for ${escapeHtml(monthLabel)}.</div>`;

    return `
      <div class="page-heading salary-month-heading"><div><h3>${escapeHtml(monthLabel)} payslip</h3><p>Pay period: ${escapeHtml(payPeriodLabel(summary.periodStart, summary.periodEnd))}. Payday is the last day of the month.</p></div></div>
      <div class="stats-grid salary-stats">
        ${statCard("Attendance day equivalents", attendanceDayLabel(summary.attendanceDays), "▤", "Half-day attendance counts as 0.5")}
        ${statCard("Gross pay", currencyLabel(summary.grossPay), "₱", "Basic pay plus earnings, less absence and lateness")}
        ${statCard("Total deductions", currencyLabel(summary.totalAllDeductions), "-", `${summary.lateMinutes} late minutes plus absences and payroll items`)}
        ${statCard("Estimated net salary", currencyLabel(summary.netSalary), "₱", "Gross pay less deductions")}
        ${statCard("Absent days", summary.absentDays ?? "Not set", "!", "Scheduled days without attendance")}
      </div>
      <section class="panel section-spacer thirteenth-month-panel">
        <div class="panel-header"><div><h3 class="panel-title">Estimated 13th-month pay</h3><p class="panel-description">${thirteenthMonth.monthsIncluded} month${thirteenthMonth.monthsIncluded === 1 ? "" : "s"} from your company start month through the current month in ${thirteenthMonth.year}.</p></div></div>
        <div class="thirteenth-month-content"><strong class="thirteenth-month-amount">${currencyLabel(thirteenthMonth.estimatedAmount)}</strong><p class="thirteenth-month-note">Basic-pay basis (current monthly salary × ${thirteenthMonth.monthsIncluded} months): ${currencyLabel(thirteenthMonth.basicPayBasis)} ÷ 12. Months count from your company start month through the current month. Attendance, absence, and lateness do not affect this estimate. Holiday premiums, overtime, allowances, and other additions are excluded because past salary rates are not stored.</p></div>
      </section>
      <p class="small-note">${escapeHtml(absenceNote)} Absence deductions use completed scheduled workdays only; today and future dates are not counted.</p>
      <section class="panel section-spacer payslip-screen">
        <div class="panel-header"><div><h3 class="panel-title">Your ${escapeHtml(monthLabel)} payslip</h3><p class="panel-description">Generated from your attendance and payroll details entered by your administrator.</p></div><button class="secondary-btn" type="button" data-print-my-payslip>Print / Save as PDF</button></div>
        ${payslipMarkup({ name: salary.employeeName, position: salary.position }, summary)}
      </section>
      <div id="payslip-print-area" class="payslip-print-area" hidden></div>
      <section class="panel section-spacer">
        <div class="panel-header"><div><h3 class="panel-title">Monthly attendance and pay</h3><p class="panel-description">Your selected schedule is ${user.workShift === "late" ? "1:00 PM–10:00 PM" : "8:00 AM–5:00 PM"}. Overtime is tracked after your scheduled shift; overtime pay is entered by your administrator.</p></div></div>
        ${dayRows}
      </section>`;
  }

  async function renderEmployeePage(user, view) {
    const page = document.getElementById("page-content");
    const attendancePersonLabel = user.role === "student" ? "Student" : "Employee";
    page.innerHTML = dashboardLoadingSkeleton(view, user);
    if (view === "salary") {
      await renderEmployeeSalaryPage(page, user);
      return;
    }
    const scope = view === "history" ? "history" : "today";
    const { entries, activeSession, scheduleTime, totalAttendanceDays } = await api(`/api/attendance?scope=${scope}`);
    if (view === "history") {
      page.innerHTML = `
        <div class="page-heading"><div><h2>My attendance</h2><p>Your recorded work sessions.</p></div><span class="date-pill" id="attendance-record-count">${entries.length} ${entries.length === 1 ? "session" : "sessions"}</span></div>
        <section class="panel"><div class="panel-header"><div><h3 class="panel-title">Attendance history</h3><p class="panel-description">Filter your records by date. All times are shown in your device's local time zone.</p></div></div>${attendanceDateFilters()}<div id="attendance-table">${attendanceTable(entries, "", attendancePersonLabel)}</div></section>`;
      let requestId = 0;
      bindAttendanceDateFilters(async () => {
        const currentRequestId = ++requestId;
        try {
          const query = attendanceDateQuery(
            document.getElementById("attendance-from").value,
            document.getElementById("attendance-to").value
          );
          const { entries: filteredEntries } = await api(`/api/attendance?scope=history${query}`);
          if (currentRequestId !== requestId) return;
          document.getElementById("attendance-record-count").textContent =
            `${filteredEntries.length} ${filteredEntries.length === 1 ? "session" : "sessions"}`;
          document.getElementById("attendance-table").innerHTML = attendanceTable(filteredEntries, "", attendancePersonLabel);
        } catch (error) {
          if (currentRequestId === requestId) showToast(error.message || "Could not filter attendance.");
        }
      });
      return;
    }
    const today = entries;
    const active = activeSession;
    const completedTodayMinutes = today.reduce((sum, entry) => sum + entry.workedMinutes, 0);
    const minutesToday = completedTodayMinutes;
    const overtimeMinutesToday = today.reduce((sum, entry) => sum + entry.overtimeMinutes, 0);
    const firstIn = today.length
      ? formatTime(today[0].morningClockIn || today[0].afternoonClockIn || today[0].eveningClockIn)
      : "—";
    const todayEntry = today[0];
    const isLateShift = user.workShift === "late";
    const willRecordEveningOut = active?.activePeriod === "afternoon" && scheduleTime >= "18:00";
    const canTimeIn = !active && !todayEntry?.eveningClockOut;
    const canTimeOut = !todayEntry?.eveningClockOut;
    const nextPeriod = isLateShift
      ? todayEntry?.afternoonClockOut ? "evening" : "afternoon"
      : todayEntry?.morningClockOut ? "afternoon" : "morning";
    const bannerTitle = active
      ? willRecordEveningOut
        ? "Ready to record Evening Out"
        : `You're clocked in for the ${active.activePeriod} session`
      : todayEntry?.complete
        ? "Today's sessions are complete"
        : todayEntry?.morningClockOut
          ? "Morning session complete"
          : "Ready to start your shift?";
    const bannerDescription = active
      ? willRecordEveningOut
        ? `Clocked in at ${formatTime(active.afternoonClockIn)}. Choose Time Out and scan the workplace QR; this will be recorded as Evening Out.`
        : `Clocked in at ${formatTime(active[`${active.activePeriod}ClockIn`])}. Choose Time Out and scan the workplace QR when you're ready to end the ${active.activePeriod} session.`
      : todayEntry?.complete
        ? todayEntry.eveningClockOut
          ? "Today's attendance sessions are complete."
          : todayEntry.halfDay
            ? `${todayEntry.eveningClockIn && !todayEntry.afternoonClockIn ? "Evening" : "Afternoon"} attendance recorded as a half day. Choose Time In to start another session if needed.`
            : todayEntry.afternoonClockOut
              ? "Choose Time In to start your evening session if you are working overtime."
              : "You have recorded today's attendance sessions."
        : todayEntry?.morningClockOut
            ? todayEntry?.eveningClockIn
              ? "Your evening session has started. Choose Time Out when it ends."
              : todayEntry?.afternoonClockOut
                ? "Choose Time In to start your evening session."
                : "Choose Time In to start your afternoon session."
          : `Choose Time In to start your ${isLateShift ? "afternoon" : "morning"} session.`;
    page.innerHTML = `
      <section class="employee-banner">
        <div><h2>${bannerTitle}</h2><p>${bannerDescription}</p><div class="clock-status"><span class="live-dot"></span>${active ? willRecordEveningOut ? "Time Out will be recorded as Evening Out" : `Your ${active.activePeriod} session is active` : todayEntry?.complete ? todayEntry.halfDay ? "Afternoon half-day attendance recorded" : isLateShift ? "Afternoon and evening sessions recorded" : "Morning and afternoon sessions recorded" : `Next session: ${todayEntry?.afternoonClockOut ? "evening" : nextPeriod}`}</div></div>
        <div class="attendance-clock-actions" role="group" aria-label="Attendance actions">
          <button type="button" id="clock-in-action" class="clock-button" data-clock-action="clock_in" ${canTimeIn ? "" : "disabled"}>Time In</button>
          <button type="button" id="clock-out-action" class="clock-button clock-out" data-clock-action="clock_out" ${canTimeOut ? "" : "disabled"}>Time Out</button>
        </div>
      </section>
      <section class="panel scan-panel">
        <div class="panel-header"><div><h3 class="panel-title">Scan the workplace QR</h3><p class="panel-description">Choose Time In or Time Out above, then scan the current workplace QR code. Time Out can be recorded even if that session has no Time In.</p></div></div>
        <div class="scan-content">
          <div class="scanner-frame">
            <video id="qr-camera" playsinline muted aria-label="Camera preview for QR scanning"></video>
            <div id="scanner-overlay" class="scanner-overlay" aria-hidden="true" hidden>
              <div class="scanner-target">
                <span class="scanner-corner scanner-corner-top-left"></span>
                <span class="scanner-corner scanner-corner-top-right"></span>
                <span class="scanner-corner scanner-corner-bottom-left"></span>
                <span class="scanner-corner scanner-corner-bottom-right"></span>
                <span class="scanner-beam"></span>
              </div>
              <span class="scanner-overlay-label">Align the QR code inside the frame</span>
            </div>
            <div id="scanner-placeholder" class="scanner-placeholder"><span class="scanner-symbol">▣</span><span>Your camera preview will appear here.</span></div>
          </div>
        <div class="scanner-actions"><p id="scanner-status" class="scanner-status">Choose Time In or Time Out above to start the camera scanner.</p><button type="button" id="stop-qr-scan" class="secondary-btn" hidden>Stop camera</button></div>
        </div>
      </section>
      <div class="stats-grid employee-stats">
        ${statCard("First clock-in", firstIn, "◷", "Today's first session")}
        ${statCard("Hours completed", `${Math.floor(minutesToday / 60)}h ${String(minutesToday % 60).padStart(2, "0")}m`, "⌁", "Completed sessions today")}
        ${statCard("Overtime", minuteLabel(overtimeMinutesToday), "+", `Time worked after ${isLateShift ? "10:00 PM" : "your scheduled evening start"}`)}
        ${statCard("Attendance days", totalAttendanceDays, "▤", "Recorded attendance dates")}
      </div>
      <section class="panel section-spacer">
        <div class="panel-header"><div><h3 class="panel-title">Today's attendance</h3><p class="panel-description">${isLateShift ? "Your 1:00 PM–10:00 PM shift uses Afternoon In/Out and Evening In/Out. Choose Time In or Time Out before scanning the workplace QR." : "Your 8:00 AM–5:00 PM shift uses Morning In/Out and Afternoon In/Out. Choose Time In or Time Out before scanning the workplace QR."}</p></div><button type="button" class="secondary-btn" id="history-link">Full history</button></div>
        ${attendanceTable(today, "", attendancePersonLabel)}
      </section>
      <p class="small-note">Your attendance records are saved securely.</p>`;
    document.getElementById("clock-in-action").addEventListener("click", () => startScanner("clock_in"));
    document.getElementById("clock-out-action").addEventListener("click", () => startScanner("clock_out"));
    document.getElementById("stop-qr-scan").addEventListener("click", () => {
      stopScanner();
      document.getElementById("scanner-placeholder").hidden = false;
      document.getElementById("scanner-status").textContent = "Camera stopped. Scan the current workplace QR when you're ready.";
    });
    document.getElementById("history-link").addEventListener("click", () => {
      setActiveView("history", user);
      renderDashboard(user);
    });
  }

  async function generateKioskQr(action) {
    const kioskId = activeKioskId;
    const buttons = document.querySelectorAll("[data-generate-qr]");
    const status = document.getElementById("kiosk-qr-status");
    const canvas = document.getElementById("kiosk-qr-canvas");
    const placeholder = document.getElementById("kiosk-qr-placeholder");
    const actionName = action === "auto" ? "Attendance" : action === "clock_in" ? "Time-in" : "Time-out";
    if (!kioskId || !status || !canvas || !placeholder) return;
    buttons.forEach((button) => { button.disabled = true; });
    document.getElementById("kiosk-qr-title").textContent = `${actionName} QR code`;
    document.getElementById("kiosk-qr-scan-label").textContent = action === "auto"
      ? "Scan to clock in or out"
      : action === "clock_in"
        ? "Scan to time in"
        : "Scan to time out";
    document.getElementById("kiosk-qr-description").textContent = action === "auto"
      ? "The system will choose the next in or out scan and attendance period."
      : action === "clock_in"
        ? "Employees scan this when they arrive to start work."
        : "Employees scan this when they finish work.";
    status.textContent = "Generating a secure code…";
    placeholder.textContent = "Generating QR code…";
    placeholder.hidden = false;
    placeholder.classList.remove("qr-error");
    canvas.getContext("2d").clearRect(0, 0, canvas.width, canvas.height);
    try {
      const { token } = await api("/api/admin/attendance/qr-challenge", {
        method: "POST",
        body: JSON.stringify({ kioskId, action })
      });
      const { default: QRCode } = await import("qrcode");
      await QRCode.toCanvas(canvas, token, {
        width: 280,
        margin: 2,
        errorCorrectionLevel: "H",
        color: { dark: "#17243b", light: "#ffffff" }
      });
      const logo = new Image();
      logo.src = "/fttc.png";
      await logo.decode();
      const context = canvas.getContext("2d");
      const logoSize = 72;
      const backingSize = 82;
      const logoX = (canvas.width - logoSize) / 2;
      const logoY = (canvas.height - logoSize) / 2;
      context.fillStyle = "#ffffff";
      context.fillRect(
        (canvas.width - backingSize) / 2,
        (canvas.height - backingSize) / 2,
        backingSize,
        backingSize
      );
      context.drawImage(logo, logoX, logoY, logoSize, logoSize);
      placeholder.hidden = true;
      status.textContent = "Active until this kiosk is closed.";
    } catch (error) {
      status.textContent = error.message || "Could not generate the QR code.";
      placeholder.textContent = "Could not generate the QR code.";
      placeholder.classList.add("qr-error");
    } finally {
      buttons.forEach((button) => { button.disabled = false; });
    }
  }

  async function closeKiosk() {
    if (!activeKioskId) {
      stopKioskAttendanceScanPolling();
      return;
    }
    const kioskId = activeKioskId;
    await api("/api/admin/attendance/close-kiosk", {
      method: "POST",
      body: JSON.stringify({ kioskId })
    });
    stopKioskAttendanceScanPolling();
    activeKioskId = null;
  }

  function startKioskAttendanceScanPolling(kioskId) {
    stopKioskAttendanceScanPolling();
    let after = 0;
    let hasDisplayedAttendanceScan = false;
    let isPolling = false;
    const pollAttendanceScans = async () => {
      if (isPolling || activeKioskId !== kioskId || activeView !== "kiosk") return;
      isPolling = true;
      try {
        const params = new URLSearchParams({ kioskId, after: String(after) });
        const response = await api(`/api/admin/attendance/kiosk-scans?${params.toString()}`);
        if (activeKioskId !== kioskId || activeView !== "kiosk") return;
        after = Math.max(after, Number(response.nextCursor) || after);
        response.scans.forEach(speakKioskAttendanceScan);
        const latestAttendanceScan = response.scans[response.scans.length - 1];
        if (latestAttendanceScan) {
          const content = document.getElementById("kiosk-live-scan-content");
          if (content) {
            content.innerHTML = kioskAttendanceScanMarkup(latestAttendanceScan);
            hasDisplayedAttendanceScan = true;
            if (kioskAttendanceDismissTimer !== null) {
              window.clearTimeout(kioskAttendanceDismissTimer);
            }
            kioskAttendanceDismissTimer = window.setTimeout(() => {
              kioskAttendanceDismissTimer = null;
              if (activeKioskId !== kioskId || activeView !== "kiosk") return;
              const scanContent = document.getElementById("kiosk-live-scan-content");
              if (!scanContent) return;
              scanContent.innerHTML = kioskAttendanceScanEmptyMarkup();
              hasDisplayedAttendanceScan = false;
              const status = document.getElementById("kiosk-live-scan-status");
              if (status) status.textContent = "Waiting for an attendance scan";
            }, 10000);
          }
        }
        document.getElementById("kiosk-live-scan-status").textContent =
          hasDisplayedAttendanceScan ? "Live · updates automatically" : "Waiting for an attendance scan";
      } catch (error) {
        const status = document.getElementById("kiosk-live-scan-status");
        if (status && activeKioskId === kioskId) {
          status.textContent = `Live update unavailable: ${error.message || "retrying connection…"}`;
        }
      } finally {
        isPolling = false;
      }
    };

    void pollAttendanceScans();
    kioskAttendanceScanTimer = window.setInterval(pollAttendanceScans, 2000);
  }

  function stopKioskAttendanceScanPolling() {
    if (kioskAttendanceScanTimer !== null) {
      window.clearInterval(kioskAttendanceScanTimer);
      kioskAttendanceScanTimer = null;
    }
    if (kioskAttendanceDismissTimer !== null) {
      window.clearTimeout(kioskAttendanceDismissTimer);
      kioskAttendanceDismissTimer = null;
    }
    if ("speechSynthesis" in window) {
      window.speechSynthesis.cancel();
    }
  }

  function startKioskClock() {
    if (kioskClockTimer !== null) {
      window.clearInterval(kioskClockTimer);
    }

    const updateClock = () => {
      const clock = document.getElementById("kiosk-live-clock");
      if (!clock) {
        window.clearInterval(kioskClockTimer);
        kioskClockTimer = null;
        return;
      }

      clock.textContent = new Intl.DateTimeFormat("en-PH", {
        hour: "2-digit",
        minute: "2-digit",
        second: "2-digit",
        hour12: true
      }).format(new Date());
    };

    updateClock();
    kioskClockTimer = window.setInterval(updateClock, 1000);
  }

  function speakKioskAttendanceScan(scan) {
    const [period, action] = scan.action.split("_");
    if (!["in", "out"].includes(action)) return;

    speakKioskAnnouncement(`Your ${period} time ${action} has been recorded.`);
  }

  function speakKioskAnnouncement(message) {
    if (!("speechSynthesis" in window) || typeof SpeechSynthesisUtterance !== "function") return;

    const voices = window.speechSynthesis.getVoices();
    const voice = voices.find((candidate) => /^en-GB/i.test(candidate.lang))
      || voices.find((candidate) => /^en/i.test(candidate.lang));
    const utterance = new SpeechSynthesisUtterance(message);
    utterance.lang = voice?.lang || "en-GB";
    utterance.rate = 0.9;
    utterance.pitch = 0.9;
    utterance.volume = 1;
    if (voice) utterance.voice = voice;
    window.speechSynthesis.resume();
    window.speechSynthesis.speak(utterance);
  }

  function kioskAttendanceScanEmptyMarkup() {
    return `<div class="kiosk-live-scan-empty"><strong>Ready to scan</strong><span>Student or employee name and photo will appear here.</span></div>`;
  }

  function kioskAttendanceScanMarkup(scan) {
    const [period, action] = scan.action.split("_");
    const actionLabel = action === "in" ? "Time in" : "Time out";
    const roleLabel = scan.role === "employee" ? "Employee" : "Student";

    return `<div class="kiosk-live-student">
      <div class="kiosk-live-student-avatar">${profileAvatar(scan)}</div>
      <span class="kiosk-live-student-label">${escapeHtml(roleLabel)} · Attendance recorded</span>
      <strong class="kiosk-live-student-name">${escapeHtml(scan.name)}</strong>
      <span class="kiosk-live-student-event">${escapeHtml(period)} ${actionLabel} · ${formatTime(scan.scannedAt)}</span>
      <div class="kiosk-live-student-expiry" aria-hidden="true"><span></span></div>
    </div>`;
  }

  window.addEventListener("beforeunload", () => {
    stopKioskAttendanceScanPolling();
    if (!activeKioskId || activeView !== "kiosk") return;
    const body = new URLSearchParams({
      _token: document.querySelector('meta[name="csrf-token"]')?.content || "",
      kioskId: activeKioskId
    });
    navigator.sendBeacon("/api/admin/attendance/close-kiosk", body);
    activeKioskId = null;
  });

  async function startScanner(action) {
    if (scannerControls || scannerBusy) return;
    const video = document.getElementById("qr-camera");
    const status = document.getElementById("scanner-status");
    const actionButton = document.querySelector(`[data-clock-action="${action}"]`);
    const stopButton = document.getElementById("stop-qr-scan");
    const placeholder = document.getElementById("scanner-placeholder");
    const overlay = document.getElementById("scanner-overlay");
    if (!video || !status || !actionButton || actionButton.disabled || !stopButton || !placeholder || !overlay) return;
    video.scrollIntoView({ behavior: "smooth", block: "center" });
    scannerBusy = true;
    status.textContent = `Starting camera for ${action === "clock_in" ? "Time In" : "Time Out"}…`;
    try {
      const { BrowserQRCodeReader } = await import("@zxing/browser");
      const reader = new BrowserQRCodeReader();
      scannerControls = await reader.decodeFromVideoDevice(undefined, video, async (result, _error, controls) => {
        if (!result || scannerBusy) return;
        scannerBusy = true;
        stopCamera(controls);
        stopButton.hidden = true;
        overlay.hidden = true;
        placeholder.hidden = false;
        status.textContent = "QR code scanned. Recording your attendance…";
        try {
          const response = await api("/api/attendance/scan-qr", {
            method: "POST",
            body: JSON.stringify({ token: result.getText(), action })
          });
          showToast(response.message);
          const { user } = await api("/api/auth/me");
          await renderDashboard(user);
        } catch (error) {
          status.textContent = error.message || "This code could not be used. Scan the current workplace QR.";
          scannerBusy = false;
        }
      });
      placeholder.hidden = true;
      overlay.hidden = false;
      stopButton.hidden = false;
      scannerBusy = false;
      status.textContent = `Point your camera at the workplace QR to record ${action === "clock_in" ? "Time In" : "Time Out"}.`;
    } catch (error) {
      scannerControls = null;
      scannerBusy = false;
      stopButton.hidden = true;
      overlay.hidden = true;
      placeholder.hidden = false;
      status.textContent = error.name === "NotAllowedError"
        ? "Camera access was denied. Allow camera access in your browser and try again."
        : error.message || "Could not start the camera. Use HTTPS or localhost and check camera permissions.";
    }
  }

  function stopCamera(controls = scannerControls) {
    if (controls) {
      controls.stop();
      if (scannerControls === controls) scannerControls = null;
    }
    const video = document.getElementById("qr-camera");
    if (video) {
      video.pause();
      video.srcObject?.getTracks().forEach((track) => track.stop());
    }
  }

  function stopScanner() {
    stopCamera();
    scannerBusy = false;
    const overlay = document.getElementById("scanner-overlay");
    if (overlay) overlay.hidden = true;
  }

  async function initialize() {
    const resetParams = new URLSearchParams(window.location.search);
    const resetToken = resetParams.get("reset_token");
    if (resetToken) {
      const email = resetParams.get("email") || "";
      renderAuth("reset", email ? "" : "This reset link is incomplete. Request a new link.", {
        token: resetToken,
        email
      });
      return;
    }

    try {
      const { user } = await api("/api/auth/me");
      activeView = sessionStorage.getItem(dashboardViewKey(user)) || "overview";
      await renderDashboard(user);
    } catch (error) {
      if (error.status === 401) {
        renderAuth("login");
        return;
      }
      renderAuth("login", `${error.message || "Could not connect to the server."} Start Daymark with npm start, then open http://localhost:3000.`);
    }
  }

  initialize();
}());
