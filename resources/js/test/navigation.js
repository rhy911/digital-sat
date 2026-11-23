import { state } from './state.js';
import { pausePracticeAttempt, refreshAssignmentTimer, showAttemptControlOverlay, startTimer, syncTimer, syncTimerFromServer } from './timer.js';
import { 
  updateQuestionButtonStates,
  generateQuestionButtons,
  showLoadingScreen,
  hideLoadingScreen,
  showCustomConfirm,
  showCustomAlert
} from './ui.js';
import { pollForScoringResult, describeSubmitError } from './scoring.js';
import { showInterSectionBreak, initializeBreakControls } from './break.js';
import {
  initializeHighlightFeature,
  initializeQuestionTracking,
  initializeResizablePanels,
  preventNormalCursorBehavior,
  initializeSprInputValidation,
  initializeDesmosCalculator,
  initializeSimpleFullscreen
} from './features.js';

let autosaveInitialized = false;
let autosaveTimer = null;

// Autosave runs single-flight. SPR answers mutate one character at a time, so the
// old fire-and-forget autosave put 4-5 overlapping POSTs on the wire for a single
// typed answer — and fetch does not guarantee delivery order, so the payload
// carrying "1" could land after the one carrying "12.5" and win the upsert. The
// student was then graded on a half-typed answer. Only one request may be in
// flight; anything typed meanwhile is coalesced into ONE follow-up that re-reads
// the DOM, so the last write always carries the newest value.
let autosaveInFlight = false;
let autosavePending = false;
let lastAutosaveStartedAtMs = 0;
// Floor between requests. Keeps continuous typing under the route's
// throttle:60,1 — a 429 there is swallowed by the catch below, which is how an
// edit could go missing entirely.
const MIN_AUTOSAVE_GAP_MS = 1200;

export function initSecurity() {
  // Block DevTools shortcuts
  document.addEventListener('keydown', function(e) {
    if (e.key === 'F12' || 
        (e.ctrlKey && e.shiftKey && (e.key === 'I' || e.key === 'J')) || 
        (e.ctrlKey && e.key === 'U')) {
      e.preventDefault();
      return false;
    }
  });

  // Block right-click
  document.addEventListener('contextmenu', e => e.preventDefault());

  // Warn on tab close / F5
  window.addEventListener('beforeunload', function(e) {
    if (window.isNavigatingLegitimately) return;
    // If the user hasn't finished the test, show the warning
    if (document.getElementById('timerDisplay')) {
      e.preventDefault();
      e.returnValue = ''; // Standard behavior
    }
  });

  // Block back button
  history.pushState(null, null, location.href);
  window.addEventListener('popstate', function() {
    history.pushState(null, null, location.href);
    showCustomAlert('You cannot use the Back button during a test.');
  });

  // Intercept engine exit triggers without inline handlers
  document.addEventListener('click', (e) => {
    const exitTrigger = e.target.closest('[data-engine-exit]');
    if (!exitTrigger || exitTrigger.hasAttribute('onclick')) return;
    e.preventDefault();
    confirmExitTest(exitTrigger.getAttribute('href') || undefined);
  });
}

export function confirmExitTest(targetUrl) {
  const destination = targetUrl || (typeof window !== 'undefined' ? window.homeUrl : '') || (typeof window !== 'undefined' && window.isGuestPublicTrial ? '/try' : '/home');
  const isDemo = typeof window !== 'undefined' && Boolean(window.isPublicTrialDemo);
  const isPublicTrial = typeof window !== 'undefined' && Boolean(window.isPublicTrial);
  const title = isDemo ? 'Exit Interface Demo' : (isPublicTrial ? 'Exit Practice Test' : 'Exit Exam');
  const message = isDemo
    ? 'Are you sure you want to exit the interface demo? Any answers will not be saved.'
    : 'Are you sure you want to exit? Your progress will be saved.';
  const confirmText = isDemo ? 'Exit Demo' : 'Exit';
  const cancelText = 'Stay';

  if (typeof window !== 'undefined' && typeof window.showCustomConfirm === 'function') {
    return window.showCustomConfirm(message, 'warning', title, confirmText, cancelText).then((confirmed) => {
      if (confirmed) {
        window.isNavigatingLegitimately = true;
        window.location.href = destination;
      }
      return Boolean(confirmed);
    });
  }

  if (typeof window !== 'undefined') {
    window.isNavigatingLegitimately = true;
    window.location.href = destination;
  }
  return Promise.resolve(true);
}

if (typeof window !== 'undefined') {
  window.confirmExitTest = confirmExitTest;
}

document.addEventListener('test-timer-expired', () => {
  submitModule({ skipConfirm: true, timedOut: true });
});

document.addEventListener('assignment-module-advanced', event => {
  if (state.isOnSectionBreak || state.isSubmitting) return;
  if (event.detail?.url) navigateModule(event.detail.url);
});

document.addEventListener('assignment-timer-unavailable', () => {
  showCustomAlert(
    'We could not verify this test attempt. Return to your assignments and reopen it to continue.',
    'warning',
    'Test timer unavailable'
  ).then(() => {
    window.isNavigatingLegitimately = true;
    window.location.href = window.homeUrl || '/home';
  });
});

// Ensure initSecurity is called when app starts
document.addEventListener('DOMContentLoaded', () => {
  if(document.getElementById('timerDisplay')) {
    initSecurity();
    initQuestionTiming();
  }
});

export function initQuestionTiming() {
  state.questionTimings = window.savedQuestionTimes || {};
  state.questionActiveStartedAtMs = Date.now();
}

export function updateActiveQuestionTime() {
  if (state.questionActiveStartedAtMs && !state.isPaused && !state.isSubmitting) {
    const elapsedMs = Date.now() - state.questionActiveStartedAtMs;
    const elapsedSeconds = Math.floor(elapsedMs / 1000);
    if (elapsedSeconds > 0) {
      const qEl = state.questionElements[state.currentQuestionIndex];
      if (qEl) {
        const qId = qEl.dataset.questionId;
        if (qId) {
          state.questionTimings[qId] = (state.questionTimings[qId] || 0) + elapsedSeconds;
        }
      }
      // Reset startedAtMs to account for the time just added, minus remainder
      state.questionActiveStartedAtMs = Date.now() - (elapsedMs % 1000);
    }
  }
}

document.addEventListener('test-timer-paused', () => {
  updateActiveQuestionTime();
  state.questionActiveStartedAtMs = null;
});

document.addEventListener('test-timer-resumed', () => {
  state.questionActiveStartedAtMs = Date.now();
});

export function isReviewSectionVisible() {
  const reviewSection = document.getElementById("review-section");
  return reviewSection && !reviewSection.classList.contains("hidden");
}

export function updateNavigationButtons() {
  const nextButton = document.getElementById('nextButton');
  if (nextButton) {
    if (window.isPublicTrialDemo && isReviewSectionVisible() && !window.previewNextUrl) {
      nextButton.textContent = 'Finish demo';
    } else {
      nextButton.textContent = 'Next';
    }
  }
  if (state.backButton) {
    const isReviewVisible = isReviewSectionVisible();
    state.backButton.style.display = state.currentQuestionIndex === 0 && !isReviewVisible ? "none" : "block";
  }
}

export function showQuestion(index) {
  updateActiveQuestionTime();

  const reviewSection = document.getElementById("review-section");
  const resizableContainer = document.querySelector(".resizable-container");

  if (reviewSection) reviewSection.classList.add("hidden");
  if (resizableContainer) resizableContainer.classList.remove("hidden");

  state.currentQuestionIndex = index;

  state.questionElements.forEach((el, i) => el.classList.toggle("hidden", i !== index));
  state.passageElements.forEach((el, i) => el.classList.toggle("hidden", i !== index));

  // Layout logic for Math and SPR
  const currentQuestionEl = state.questionElements[index];
  const sectionType = currentQuestionEl.dataset.sectionType;
  const questionType = currentQuestionEl.dataset.questionType;

  const leftPanel = document.querySelector('.resizable-panel.left-panel');
  const rightPanel = document.querySelector('.resizable-panel.right-panel');
  const resizer = document.querySelector('.resizer');

  if (sectionType === 'math' && questionType !== 'student_produced_response') {
    // 1-column layout for non-SPR Math
    if (leftPanel) leftPanel.classList.add('hidden');
    if (resizer) resizer.classList.add('hidden');
    if (rightPanel) {
      rightPanel.style.flex = '0 0 100%';
      rightPanel.style.maxWidth = 'none'; // Full width for panel
      rightPanel.style.margin = '0';

      // Apply width limit to question content, not the panel itself
      state.questionElements.forEach(q => {
        q.style.maxWidth = '800px';
        q.style.margin = '0 auto';
      });
    }
  } else {
    // Standard 2-column layout
    if (leftPanel) {
      leftPanel.classList.remove('hidden');
      leftPanel.style.flex = state.panelStates[index] ? `0 0 ${state.panelStates[index].left}%` : '0 0 50%';
    }
    if (resizer) resizer.classList.remove('hidden');
    if (rightPanel) {
      rightPanel.style.flex = state.panelStates[index] ? `0 0 ${state.panelStates[index].right}%` : '0 0 49%';
      rightPanel.style.maxWidth = 'none';
      rightPanel.style.margin = '0';
      rightPanel.style.paddingTop = '40px';

      // Reset question content width for 2-column mode
      state.questionElements.forEach(q => {
        q.style.maxWidth = 'none';
        q.style.margin = '0';
      });
    }
  }

  if (state.questionNumberSpan) state.questionNumberSpan.textContent = index + 1;

  if (rightPanel) rightPanel.scrollTop = 0;
  if (leftPanel) leftPanel.scrollTop = 0;

  const popoverBtn = document.querySelector(".popover-btn");
  if (popoverBtn) popoverBtn.classList.remove("hidden");

  updateNavigationButtons();
  updateQuestionButtonStates();

  // Fast-path: ensure current question media is processed
  const currentPassageEl = state.passageElements[index];
  if (currentQuestionEl) preprocessQuestionMedia(currentQuestionEl);
  if (currentPassageEl) preprocessQuestionMedia(currentPassageEl);

  // If formulas were not pre-rendered, render fallback
  if (window.smartRenderMath) {
    if (currentQuestionEl?.querySelector('.latex-pending[data-math-state="pending"]')) {
      window.smartRenderMath(currentQuestionEl);
    }
    if (currentPassageEl && !currentPassageEl.classList.contains('hidden') && currentPassageEl.querySelector('.latex-pending[data-math-state="pending"]')) {
      window.smartRenderMath(currentPassageEl);
    }
  }
}

export function preprocessQuestionMedia(container) {
  const root = container || document;
  const processElements = root.querySelectorAll?.('.stem-text, .answer-option label, .passage-container')
    ? Array.from(root.querySelectorAll('.stem-text, .answer-option label, .passage-container'))
    : [];

  if (root.matches?.('.stem-text, .answer-option label, .passage-container')) {
    processElements.push(root);
  }

  processElements.forEach(area => {
    if (area.classList.contains('media-processed')) return;

    const originalHTML = area.innerHTML;
    const newHTML = originalHTML.replace(/(?<!\!)\[Media:([^\]]+)\]/gi, (match, filename) => {
      const safeFilename = filename.trim();
      if (!/^[A-Za-z0-9]{20}\.(jpe?g|png|gif|webp|svg)$/i.test(safeFilename)) {
        return match;
      }

      return `<img src="/media/${safeFilename}" alt="${safeFilename}" class="question-media img-fluid">`;
    });

    if (newHTML !== originalHTML) {
      area.innerHTML = newHTML;
    }
    area.classList.add('media-processed');
  });
}

export function showReviewSection() {
  updateActiveQuestionTime();

  state.questionElements.forEach(el => el.classList.add("hidden"));
  state.passageElements.forEach(el => el.classList.add("hidden"));
  state.currentQuestionIndex = state.totalQuestions;

  const reviewSection = document.getElementById("review-section");
  const resizableContainer = document.querySelector(".resizable-container");

  if (reviewSection) reviewSection.classList.remove("hidden");
  if (resizableContainer) resizableContainer.classList.add("hidden");

  const popoverBtn = document.querySelector(".popover-btn");
  if (popoverBtn) popoverBtn.classList.add("hidden");

  updateNavigationButtons();
  updateQuestionButtonStates();
}

export function nextQuestion() {
  if (isReviewSectionVisible()) {
    submitModule();
    return;
  }
  if (state.currentQuestionIndex < state.totalQuestions - 1) {
    state.currentQuestionIndex++;
    showQuestion(state.currentQuestionIndex);
  } else {
    showReviewSection();
  }
}

export function collectAnswers() {
  const answers = {};

  state.questionElements.forEach(questionEl => {
    const qId = questionEl.dataset.questionId;
    const qType = questionEl.dataset.questionType;
    if (!qId) return;

    if (qType === 'multiple_choice') {
      const selected = questionEl.querySelector('input[type="radio"]:checked');
      answers[qId] = selected ? selected.value : null;
    } else if (qType === 'student_produced_response' || qType === 'spr') {
      const input = questionEl.querySelector('.spr-input, input.answer-input, input[type="text"]');
      answers[qId] = input && input.value.trim() !== '' ? input.value.trim() : null;
    } else {
      // Generic fallback for custom/new question types to prevent silent answer loss
      const radio = questionEl.querySelector('input[type="radio"]:checked');
      const textInput = questionEl.querySelector('.spr-input, input.answer-input, input[type="text"], textarea');
      if (radio) {
        answers[qId] = radio.value;
      } else if (textInput && textInput.value.trim() !== '') {
        answers[qId] = textInput.value.trim();
      } else {
        answers[qId] = null;
      }
      console.warn(`[Engine] Unknown or unhandled question type '${qType}' for question ${qId}, applied generic fallback collection.`);
    }
  });

  return answers;
}

export function initializeAutosave() {
  // The periodic timer is restarted on every call because submitModule() clears
  // it, and navigateModule() calls this again for the next module. Without this,
  // autosave would stay dead for every module after the first submission.
  if (state.autosaveIntervalId) {
    clearInterval(state.autosaveIntervalId);
    state.autosaveIntervalId = null;
  }

  // Per-module bookkeeping. A pending flag left over from the previous module would
  // fire one pointless save.
  clearTimeout(autosaveTimer);
  autosaveInFlight = false;
  autosavePending = false;
  lastAutosaveStartedAtMs = 0;

  startAutosaveInterval();

  // The document-level listeners below must only ever be bound once.
  if (autosaveInitialized) return;
  autosaveInitialized = true;

  document.addEventListener('change', (event) => {
    if (event.target.matches('.question input[type="radio"]')) {
      scheduleAutosave();
    }
  });

  document.addEventListener('input', (event) => {
    if (event.target.matches('.question .spr-input')) {
      scheduleAutosave();
    }
  });

  document.addEventListener('visibilitychange', async () => {
    if (document.visibilityState === 'hidden') {
      updateActiveQuestionTime();
    } else {
      if (!state.isPaused && !state.isSubmitting) {
        state.questionActiveStartedAtMs = Date.now();
      }
    }

    if (document.visibilityState !== 'hidden') return;
    if (state.isPaused) return;
    if (state.isSubmitting || window.assignmentModuleRecovery || window.isPreview || !window.userTestId || !window.currentModuleId) return;

    syncTimer();
    await autosaveAnswers();
    if (!window.isAssignmentAttempt) await pausePracticeAttempt();
  });
}

/**
 * Periodic autosave of elapsed time. The interval id lives on `state` so
 * submitModule() can stop it: once a module has been submitted there is nothing
 * left to save, and a stray autosave is one of the paths that could re-enter
 * submitModule().
 */
function startAutosaveInterval() {
  state.autosaveIntervalId = setInterval(() => {
    if (!state.isPaused && !state.isSubmitting && !window.assignmentModuleRecovery && !window.isPreview && window.userTestId && window.currentModuleId) {
      autosaveAnswers();
    }
  }, 15000);
}

function redirectExpiredTrial() {
  if (!window.isGuestPublicTrial) return false;
  const prefix = `sat_state_${window.userTestId}_`;
  for (const storage of [sessionStorage, localStorage]) {
    for (const key of Object.keys(storage)) {
      if (key.startsWith(prefix)) storage.removeItem(key);
    }
  }
  window.location.replace(`/try/expired?attempt=${encodeURIComponent(window.userTestId)}`);
  return true;
}

function scheduleAutosave() {
  if (state.isPaused || window.assignmentModuleRecovery || window.isPreview || !window.userTestId || !window.currentModuleId) return;

  // Assignments still save on the first keystroke (0ms) so answers are durable as
  // close to the deadline as possible; the gap floor only throttles the ones after
  // it. Practice keeps its 700ms debounce.
  const baseDelay = window.isAssignmentAttempt ? 0 : 700;
  const sinceLastStart = Date.now() - lastAutosaveStartedAtMs;
  const delay = Math.max(baseDelay, MIN_AUTOSAVE_GAP_MS - sinceLastStart, 0);

  clearTimeout(autosaveTimer);
  autosaveTimer = setTimeout(() => {
    autosaveAnswers();
  }, delay);
}

export async function autosaveAnswers() {
  if (window.assignmentModuleRecovery || window.isPreview || !window.userTestId || !window.currentModuleId) return;

  // From the moment Next is pressed the submission owns these answers. The server
  // rejects a late autosave as well, but not sending one keeps the race off the
  // wire entirely.
  if (state.isSubmitting || state.isPaused) return;

  // Coalesce instead of racing: note that something changed and send exactly one
  // follow-up after the in-flight request settles.
  if (autosaveInFlight) {
    autosavePending = true;
    return;
  }

  autosaveInFlight = true;
  lastAutosaveStartedAtMs = Date.now();

  try {
    updateActiveQuestionTime();
    const answers = collectAnswers();
    const payload = JSON.stringify({
      user_test_id: window.userTestId,
      module_id: window.currentModuleId,
      answers: answers,
      question_times: state.questionTimings
    });

    // Local state backup
    try {
      (window.isGuestPublicTrial ? sessionStorage : localStorage)
        .setItem(`sat_state_${window.userTestId}_${window.currentModuleId}`, JSON.stringify(answers));
    } catch (storageError) {
      console.warn('Could not write the local answer backup:', storageError);
    }

    try {
      const response = await fetch('/engine/test/autosave-module', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
          'X-Attempt-Control': state.attemptControlToken || ''
        },
        body: payload,
        keepalive: true,
        signal: AbortSignal.timeout(5000)
      });

      if (response.redirected && redirectExpiredTrial()) return;
      if ([403, 404, 410].includes(response.status) && redirectExpiredTrial()) return;

      if (response.status === 409) {
        const data = await response.json();
        // Fire the deadline submit at most once per module. Without this guard the
        // 15s autosave loop can re-enter submitModule every cycle once the submit
        // guard has been released, quietly stacking duplicate POSTs.
        if (data.error === 'module_expired'
            && state.expiredSubmitTriggeredFor !== window.currentModuleId) {
          state.expiredSubmitTriggeredFor = window.currentModuleId;
          await submitModule({ skipConfirm: true, timedOut: true });
          return;
        }

        // A submission for this module is already saving the answers. Nothing is
        // wrong and this payload is obsolete — drop it without warning, and do NOT
        // mark it as saved.
        if (data.error === 'submission_in_progress') return;
      }

      if (!response.ok) {
        throw new Error(`Autosave failed with status ${response.status}`);
      }

    } catch (error) {
      console.warn("Autosave failed:", error);
    }
  } finally {
    autosaveInFlight = false;

    if (autosavePending) {
      autosavePending = false;
      // Goes back through scheduleAutosave() so the follow-up re-reads the DOM and
      // respects the gap floor, rather than replaying a payload queued behind this
      // request.
      if (!state.isSubmitting) scheduleAutosave();
    }
  }
}

export async function submitModule(options = {}) {
  if (state.isSubmitting) return;

  const answers = collectAnswers();
  const skipConfirm = options.skipConfirm || false;
  if (!skipConfirm) {
    const isFinal = Boolean(window.isFinalModule);
    const hasNextDemo = window.isPublicTrialDemo && Boolean(window.previewNextUrl);
    const title = hasNextDemo
      ? "Continue to Math"
      : (window.isPublicTrialDemo ? "Finish demo" : (isFinal ? "Submit Test" : "Submit Module"));
    const message = hasNextDemo
      ? "Ready to move on to Math? You won't be able to return to Reading and Writing questions."
      : (window.isPublicTrialDemo
      ? "Finish this untimed interface demo? Your answers are not saved and no score is created."
      : (isFinal
      ? "This is the end of the test.\n\nSubmitting will finish your test and calculate your final score. You won't be able to change any answers after you submit."
      : "Are you sure you want to submit?\n\nYou won't be able to change your answers after you move on."));
    const confirmBtnText = hasNextDemo
      ? "Continue"
      : (window.isPublicTrialDemo ? "Finish demo" : (isFinal ? "Submit Test" : "Submit"));

    const confirmNext = await showCustomConfirm(
      message,
      isFinal ? "final" : "warning",
      title,
      confirmBtnText,
      "Cancel"
    );
    if (!confirmNext) {
      return;
    }
  }

  state.isSubmitting = true;

  if (state.timerInterval) {
    clearInterval(state.timerInterval);
    state.timerInterval = null;
  }

  if (window.isPreview) {
    if (window.isTeacherPreview) {
      hideLoadingScreen();
      await showCustomAlert("Teacher Preview completed! Returning to Test Builder...", "success", "Preview Completed");
      showLoadingScreen("Returning to Test Builder...");
      window.isNavigatingLegitimately = true;
      window.location.href = '/admin/teacher/test-builder';
      return;
    }
    if (window.nextModuleId) {
      navigateModule(window.previewNextUrl || `/engine/session/${window.nextModuleId}`);
    } else {
      hideLoadingScreen();
      await showCustomAlert(window.previewExitUrl ? "Interface demo complete. Choose a module or full practice test next." : "Test Preview completed! Redirecting home...", "success", "Test Completed");
      showLoadingScreen("Completing test preview...");
      window.isNavigatingLegitimately = true;
      window.location.href = window.previewExitUrl || window.homeUrl || '/home';
    }
    return;
  }

  clearTimeout(autosaveTimer);
  // Nothing left to autosave for a module that is being submitted, and a stray
  // autosave here is one of the paths that re-entered submitModule().
  if (state.autosaveIntervalId) {
    clearInterval(state.autosaveIntervalId);
    state.autosaveIntervalId = null;
  }
  showLoadingScreen("Saving responses & scoring current module...");

  // Capture before any navigation can change window.currentModuleId — the poll
  // is scoped to the module that was actually submitted.
  const submittedModuleId = window.currentModuleId;
  const MAX_MANUAL_RETRIES = 2;
  let manualRetries = 0;
  let data = null;

  try {
    // Loop only for a deliberate "Try Again"; a slow queue re-polls, never re-POSTs.
    for (;;) {
      let response = null;

      try {
        response = await fetch('/engine/test/submit-module', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            'X-Attempt-Control': state.attemptControlToken || ''
          },
          body: JSON.stringify({
            user_test_id: window.userTestId,
            module_id: submittedModuleId,
            answers: answers,
            question_times: state.questionTimings,
            timed_out: Boolean(options.timedOut)
          }),
          signal: AbortSignal.timeout(15000)
        });
      } catch (networkError) {
        // The request may well have reached the server and only the response was
        // lost. Treating this as a failure (and releasing the submit guard) is
        // what produced module_progression_conflict with no prior timeout: the
        // student pressed Next again and hit the still-held lock. Poll instead.
        console.warn('Submit POST failed in transport, falling back to polling:', networkError);
        data = await pollForScoringResult(window.userTestUlid, submittedModuleId);
        if (data.error !== 'scoring_timeout') break;
        response = null;
      }

      if (response) {
        if (response.redirected && redirectExpiredTrial()) return;
        if ([403, 404, 410].includes(response.status) && redirectExpiredTrial()) return;
        // 409 submission_in_progress means the work is already in flight for this
        // exact attempt+module. Keep polling; never re-POST.
        if (response.status === 429 || response.status === 409) {
          const body = await response.json().catch(() => ({}));

          if (body.error === 'controller_lost' || body.error === 'practice_paused') {
            state.attemptControlToken = null;
            state.isPaused = !window.isAssignmentAttempt;
            state.isSubmitting = false;
            hideLoadingScreen();
            showAttemptControlOverlay('lost');
            return;
          }

          if (body.error === 'module_not_expired') {
            state.isSubmitting = false;
            hideLoadingScreen();
            await restoreAttemptAfterSubmitFailure();
            return;
          }

          if (response.status === 429 || body.error === 'submission_in_progress') {
            data = await pollForScoringResult(window.userTestUlid, submittedModuleId);
          } else {
            data = body;
          }
        } else {
          data = await response.json();

          if (data.status === 'scoring') {
            data = await pollForScoringResult(window.userTestUlid, submittedModuleId);
          }
        }
      }

      if (!data || data.error !== 'scoring_timeout') break;

      // Budget exhausted but the submission may still be alive server-side.
      // Offer the choice rather than auto-retrying — the automatic retry is what
      // grew the queue during the incident.
      const info = describeSubmitError(data);
      hideLoadingScreen();
      const keepWaiting = await showCustomConfirm(
        info.message, info.type, info.title, 'Keep Waiting', 'Try Again'
      );

      if (keepWaiting) {
        showLoadingScreen('Still scoring — please keep this page open.');
        data = await pollForScoringResult(window.userTestUlid, submittedModuleId);
        if (data.error !== 'scoring_timeout') break;
        continue;
      }

      if (++manualRetries > MAX_MANUAL_RETRIES) break;
      showLoadingScreen('Trying again...');
    }

    data = data || {};
    if (data.error === 'trial_expired' && redirectExpiredTrial()) return;
    const timedOut = Boolean(options.timedOut || data.timed_out);

    if (data.test_completed) {
      hideLoadingScreen();
      let secondsLeft = 5;
      let completionTimer;
      let hasNavigated = false;
      let homeUrl = data.redirect_url || window.homeUrl || '/home';
      try {
        if (homeUrl.startsWith('http://') || homeUrl.startsWith('https://')) {
          const parsed = new URL(homeUrl);
          homeUrl = parsed.pathname + parsed.search + parsed.hash;
        }
      } catch {}
      const doNavigateHome = () => {
        if (hasNavigated) return;
        hasNavigated = true;
        if (completionTimer) clearInterval(completionTimer);
        window.isNavigatingLegitimately = true;
        window.location.href = homeUrl;
      };

      const isScoreTarget = Boolean(homeUrl && homeUrl.includes('/scores/'));
      const isResultTarget = Boolean(window.isPublicTrial || (homeUrl && homeUrl.includes('/result')) || isScoreTarget);
      const alertMsg = data.requires_merge
        ? `Section completed! Redirecting to choose sections to merge your full test score in <strong id="completion-countdown">5</strong> seconds.`
        : isResultTarget
          ? `Test completed. Redirecting to your results in <strong id="completion-countdown">5</strong> seconds.`
          : `Test completed. You will be redirected home in <strong id="completion-countdown">5</strong> seconds.`;
      const btnLabel = data.requires_merge
        ? "Choose Sections to Merge"
        : (isResultTarget ? "View Results" : "Back to Home");

      showCustomAlert(
        alertMsg,
        "success",
        "Test Completed",
        true,
        btnLabel
      ).then(doNavigateHome);

      completionTimer = setInterval(() => {
        secondsLeft--;
        const counterEl = document.getElementById('completion-countdown');
        if (counterEl) counterEl.textContent = secondsLeft;
        if (secondsLeft <= 0) doNavigateHome();
      }, 1000);
    } else if (data.fallback_module_id) {
      hideLoadingScreen();
      let secondsLeft = 5;
      const message = `The ${data.path} module for this section is currently unavailable. \n\nYou will be automatically re-routed to an alternative module in <span id="fallback-countdown">5</span> seconds.`;
      
      let timer;
      let hasNavigated = false;

      const doNavigate = () => {
        if (hasNavigated) return;
        hasNavigated = true;
        if (timer) clearInterval(timer);

        const confirmBtn = document.getElementById('customAlertConfirmBtn');
        if (confirmBtn) confirmBtn.click();

        navigateModule(`/engine/session/${data.fallback_module_id}`);
      };
      
      showCustomAlert(message, "warning", "Module Unavailable", true, "Re-route Now").then(() => {
        doNavigate();
      });
      
      timer = setInterval(() => {
        secondsLeft--;
        const counterEl = document.getElementById('fallback-countdown');
        if (counterEl) counterEl.textContent = secondsLeft;
        
        if (secondsLeft <= 0) {
          doNavigate();
        }
      }, 1000);
    } else if (data.next_module_id) {
      const proceedToNextModule = () => navigateModule(`/engine/session/${data.next_module_id}`);

      if (data.is_section_break) {
        hideLoadingScreen();
        const breakSecs = (data.break_duration_seconds !== undefined && data.break_duration_seconds !== null)
          ? Number(data.break_duration_seconds)
          : 600;
        const remainingBreakSecs = Number.isFinite(data.remaining_break_seconds)
          ? Number(data.remaining_break_seconds)
          : (data.break_ends_at
            ? Math.max(0, Math.ceil((new Date(data.break_ends_at).getTime() - Date.now()) / 1000))
            : Math.max(0, breakSecs));

        if (breakSecs <= 0 && window.isAssignmentAttempt) {
          proceedToNextModule();
        } else {
          state.isOnSectionBreak = true;
          showInterSectionBreak(Math.max(0, breakSecs), proceedToNextModule, {
            nextModuleId: data.next_module_numeric_id || data.next_module_id,
            waitForExplicitContinue: !window.isAssignmentAttempt,
            remainingSeconds: remainingBreakSecs,
          });
        }
      } else if (timedOut) {
        hideLoadingScreen();
        const doNavigate = () => {
          proceedToNextModule();
        };
        if (!window.isAssignmentAttempt) {
          showCustomAlert(
            'Time is up. Your saved answers were submitted. Continue when you are ready.',
            'warning',
            'Module Complete',
            true,
            'Continue'
          ).then(doNavigate);
        } else {
          let secondsLeft = 5;
          let continueTimer;
          let hasNavigated = false;
          const continueAutomatically = () => {
            if (hasNavigated) return;
            hasNavigated = true;
            if (continueTimer) clearInterval(continueTimer);
            doNavigate();
          };

          showCustomAlert(
            `Time is up. Your saved answers were submitted. Continuing to the next module in <strong id="module-continue-countdown">5</strong> seconds.`,
            'warning',
            'Module Complete',
            true,
            'Continue Now'
          ).then(continueAutomatically);

          continueTimer = setInterval(() => {
            secondsLeft--;
            const counterEl = document.getElementById('module-continue-countdown');
            if (counterEl) counterEl.textContent = secondsLeft;
            if (secondsLeft <= 0) continueAutomatically();
          }, 1000);
        }
      } else {
        proceedToNextModule();
      }
    } else {
      hideLoadingScreen();
      console.error("Submission failed", data);

      // Never render data.error verbatim — that is how students saw the literal
      // string "module_progression_conflict" on screen.
      const info = describeSubmitError(data);
      await showCustomAlert(info.message, info.type, info.title);

      if (info.recovery === 'resync') {
        await resyncToCurrentModule();
        return;
      }

      if (info.recovery === 'home') {
        window.isNavigatingLegitimately = true;
        window.location.href = window.homeUrl || '/home';
        return;
      }

      // 'retry' / 'none': the submission really is over, so let the student act.
      state.isSubmitting = false;
      await restoreAttemptAfterSubmitFailure();
    }
  } catch (error) {
    hideLoadingScreen();
    console.error("Error submitting module:", error);
    const info = describeSubmitError({ error: 'network_lost' });
    await showCustomAlert(info.message, info.type, info.title);
    state.isSubmitting = false;
    await restoreAttemptAfterSubmitFailure();
  }
}

async function restoreAttemptAfterSubmitFailure() {
  if (window.isAssignmentAttempt) {
    await refreshAssignmentTimer(window.durationMinutes ?? 32);
  } else if (state.attemptControlToken) {
    try {
      const params = new URLSearchParams({ user_test_id: String(window.userTestId), module_id: String(window.currentModuleId) });
      const response = await fetch(`/engine/test/timing?${params}`, { cache: 'no-store' });
      if (response.ok) {
        const timing = await response.json();
        if (timing.status === 'active') syncTimerFromServer(timing.remaining_seconds, performance.now());
      }
    } catch (_) {}
  }
  initializeAutosave();
}

/**
 * Put a stale tab back where the attempt actually is, instead of stranding the
 * student on a module the server has already moved past.
 */
async function resyncToCurrentModule() {
  try {
    const res = await fetch(
      `/engine/submit-status/${window.userTestUlid}?module_id=${window.currentModuleId ?? ''}`,
      { headers: { Accept: 'application/json' } }
    );
    const data = await res.json();

    if (data.test_completed) {
      window.isNavigatingLegitimately = true;
      window.location.href = data.redirect_url || window.homeUrl || '/home';
      return;
    }

    if (data.next_module_id) {
      navigateModule(`/engine/session/${data.next_module_id}`);
      return;
    }
  } catch (e) {
    console.warn('Resync failed:', e);
  }

  state.isSubmitting = false;
}

export function prevQuestion() {
  if (isReviewSectionVisible()) {
    state.currentQuestionIndex = state.totalQuestions - 1;
    showQuestion(state.currentQuestionIndex);
  } else if (state.currentQuestionIndex > 0) {
    state.currentQuestionIndex--;
    showQuestion(state.currentQuestionIndex);
  }
}

export async function navigateModule(url) {
  // Append attempt query param if exists and not already present
  if (window.userTestUlid && !url.includes('attempt=')) {
    const separator = url.includes('?') ? '&' : '?';
    url = `${url}${separator}attempt=${window.userTestUlid}`;
  }

  const isFullscreen = document.fullscreenElement || 
                       document.webkitFullscreenElement || 
                       document.mozFullScreenElement || 
                       document.msFullscreenElement;

  // Clear any existing alert modals safely
  const confirmBtn = document.getElementById('customAlertConfirmBtn');
  if (confirmBtn) {
    confirmBtn.click();
  }

  // 'redirecting' tells the caller this document stays on screen until the
  // browser paints the new one, so any covering overlay must be left in place.
  if (!isFullscreen) {
    window.isNavigatingLegitimately = true;
    window.location.href = url;
    return 'redirecting';
  }

  showLoadingScreen("Saving responses and loading next section...");
  try {
    const response = await fetch(url);
    if ((response.status === 404 || response.status === 410 || response.redirected)
        && window.isGuestPublicTrial) {
      if (response.url.includes('/try/expired')) {
        window.location.replace(response.url);
        return 'redirecting';
      }
      if (response.status === 404 || response.status === 410) {
        redirectExpiredTrial();
        return 'redirecting';
      }
    }
    if (!response.ok) {
      throw new Error(`HTTP error! status: ${response.status}`);
    }
    const htmlText = await response.text();
    const newDoc = new DOMParser().parseFromString(htmlText, 'text/html');

    // 1. Update Title
    document.title = newDoc.title;

    // 2. Update Main Content
    const currentMain = document.querySelector('main');
    const newMain = newDoc.querySelector('main');
    if (currentMain && newMain) {
      currentMain.innerHTML = newMain.innerHTML;
    }

    // 3. Update Header title & directions surgically
    const currentH1 = document.querySelector('header h1');
    const newH1 = newDoc.querySelector('header h1');
    if (currentH1 && newH1) {
      currentH1.innerHTML = newH1.innerHTML;
    }

    const currentDirections = document.querySelector('header .overflow-y-auto');
    const newDirections = newDoc.querySelector('header .overflow-y-auto');
    if (currentDirections && newDirections) {
      currentDirections.innerHTML = newDirections.innerHTML;
    }

    // 4. Update Header buttons surgically (highlight / calculator)
    const currentButtonsContainer = document.getElementById('testToolBar');
    const newButtonsContainer = newDoc.getElementById('testToolBar');
    if (currentButtonsContainer && newButtonsContainer) {
      const newCalc = newButtonsContainer.querySelector('#calculatorBtn');
      const newHighlight = newButtonsContainer.querySelector('#highlightNotesBtn');
      
      currentButtonsContainer.querySelectorAll('#calculatorBtn, #highlightNotesBtn').forEach(button => button.remove());
      
      if (newCalc) {
        currentButtonsContainer.insertBefore(newCalc.cloneNode(true), currentButtonsContainer.firstChild);
      } else if (newHighlight) {
        currentButtonsContainer.insertBefore(newHighlight.cloneNode(true), currentButtonsContainer.firstChild);
      }
    }

    // 5. Update footer popover counts and clear buttons
    const currentPopoverBtn = document.querySelector('footer .popover-btn');
    const newPopoverBtn = newDoc.querySelector('footer .popover-btn');
    if (currentPopoverBtn && newPopoverBtn) {
      currentPopoverBtn.innerHTML = newPopoverBtn.innerHTML;
    }

    const popoverTemplate = document.getElementById("popover-content");
    if (popoverTemplate) {
      const questionButtonsContainer = popoverTemplate.querySelector(".flex.flex-wrap.gap-3");
      if (questionButtonsContainer) {
        questionButtonsContainer.innerHTML = "";
      }
    }

    // 6. Extract and evaluate window variables from script inside new main/footer
    const scriptTag = Array.from(newDoc.querySelectorAll('script')).find(s => s.textContent.includes('window.nextModuleId'));
    if (scriptTag) {
      try {
        (0, eval)(scriptTag.textContent);
      } catch (err) {
        console.error("Error evaluating next module scripts:", err);
      }
    }

    state.isOnSectionBreak = false;

    // 7. Update browser history/URL without reloading
    history.pushState(null, '', url);

    // 8. Re-initialize elements and state for the new module
    // Reset state variables
    state.currentQuestionIndex = 0;
    state.totalQuestions = 0;
    state.highlightMode = false;
    state.panelStates = [];

    // Re-query DOM Elements
    state.backButton = document.getElementById("backButton");
    state.nextButton = document.getElementById("nextButton");
    state.questionElements = Array.from(document.querySelectorAll('.resizable-panel.right-panel .question'));
    state.passageElements = Array.from(document.querySelectorAll('.resizable-panel.left-panel .passage-container'));
    state.questionNumberSpan = document.querySelector(".popover-btn span:first-child");
    state.totalQuestionsSpan = document.querySelector(".popover-btn #total");

    state.totalQuestions = state.questionElements.length;
    state.panelStates = new Array(state.totalQuestions).fill(null);

    if (state.totalQuestionsSpan) state.totalQuestionsSpan.textContent = state.totalQuestions;
    if (state.questionNumberSpan) state.questionNumberSpan.textContent = state.currentQuestionIndex + 1;

    // Run initializers
    generateQuestionButtons();
    initializeQuestionTracking();
    initializeHighlightFeature();
    initializeResizablePanels();
    preventNormalCursorBehavior();
    initializeSprInputValidation();
    initializeDesmosCalculator();
    initializeSimpleFullscreen();
    initializeBreakControls();
    initializeAutosave();
    initQuestionTiming();

    // Start new timer
    const duration = window.durationMinutes ?? 32;
    state.isSubmitting = false;
    startTimer(duration);

    // Show initial question
    showQuestion(state.currentQuestionIndex);

    // Done! Hide loading
    hideLoadingScreen();

    return 'swapped';

  } catch (err) {
    console.error("Dynamic transition failed, falling back to standard redirect:", err);
    window.isNavigatingLegitimately = true;
    window.location.href = url;
    return 'redirecting';
  }
}
