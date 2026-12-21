async function postGoal(endpoint, csrf, payload) {
    const response = await fetch(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
        body: JSON.stringify(payload),
    });
    const data = typeof response.json === 'function' ? await response.json().catch(() => null) : null;
    if (!response.ok) {
        const err = new Error(
            response.status === 419 || response.status === 401
                ? 'Your session expired. Reload this page, then try saving again.'
                : (data?.message || 'Unable to save your goal. Try saving again.')
        );
        err.status = response.status;
        err.data = data;
        throw err;
    }
    if (!data || data.success !== true) {
        throw new Error('Unable to confirm your goal. Try saving again.');
    }
    return data;
}

export function studentHome({ endpoint, guideEndpoint, csrf, goal, latestScore, scores = [], guideExpanded = true, countdown = null }) {
    return {
        savedGoal: goal,
        target: goal === null ? '' : String(goal),
        latestScore,
        countdown,
        editingGoal: goal === null,
        customGoal: goal !== null && ![1200, 1300, 1400, 1500, 1600].includes(goal),
        guideExpanded,
        guideRequested: guideExpanded,
        guideSaving: false,
        guideError: '',
        guideStatus: '',
        scores,
        saving: false,
        goalError: '',
        goalInvalid: false,
        goalStatus: '',
        get chartRange() {
            if (!this.scores.length) return { min: 400, max: 1600 };
            const values = this.savedGoal === null ? this.scores : [...this.scores, this.savedGoal];
            let min = Math.max(400, Math.floor((Math.min(...values) - 50) / 100) * 100);
            let max = Math.min(1600, Math.ceil((Math.max(...values) + 50) / 100) * 100);
            if (max - min < 300) {
                min = Math.max(400, Math.min(min, max - 300));
                max = Math.min(1600, Math.max(max, min + 300));
            }
            return { min, max };
        },
        scoreY(score) {
            return 95 - ((score - this.chartRange.min) / (this.chartRange.max - this.chartRange.min)) * 90;
        },
        get goalY() { return this.scoreY(this.savedGoal); },
        async setGuide(expanded) {
            if (this.guideSaving) return;
            this.guideRequested = expanded;
            this.guideSaving = true;
            this.guideError = '';
            this.guideStatus = 'Saving guide preference…';
            try {
                const response = await fetch(guideEndpoint, {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ preference: expanded ? 'expanded' : 'hidden' }),
                });
                if (!response.ok) throw new Error(response.status === 419 || response.status === 401
                    ? 'Your session expired. Reload this page, then try again.' : 'Unable to save your guide preference. Try again.');
                const data = await response.json().catch(() => {
                    throw new Error('Unable to confirm your guide preference. Try again.');
                });
                if (data.preference !== (expanded ? 'expanded' : 'hidden')) throw new Error('Unable to confirm your guide preference. Try again.');
                this.guideExpanded = expanded;
                this.guideStatus = expanded ? 'Getting started guide shown.' : 'Getting started guide hidden.';
            } catch (error) {
                this.guideStatus = '';
                this.guideError = error instanceof TypeError ? 'Check your connection and retry saving your guide preference.' : error.message;
            } finally { this.guideSaving = false; }
        },
        get goalMessage() {
            if (this.savedGoal === null) return 'Set a target to track your score gap. You can set it later.';
            if (this.latestScore === null) return 'Complete a full practice test to see your score gap.';
            if (this.latestScore >= this.savedGoal) return 'Your latest score meets this target.';
            return `${this.savedGoal - this.latestScore} points above your latest full-test score of ${this.latestScore}.`;
        },
        editGoal() {
            this.editingGoal = true;
        },
        showCustomGoal() {
            this.customGoal = true;
            this.$nextTick(() => this.$refs.goalInput.focus());
        },
        setGoalLater() {
            this.editingGoal = false;
            this.goalError = '';
            this.goalInvalid = false;
            this.$nextTick(() => this.$refs.goalEdit.focus());
        },
        async saveGoal(clear = false) {
            if (this.saving) return;
            const value = clear ? null : Number(this.target);
            this.goalError = '';
            this.goalInvalid = false;
            this.goalStatus = '';
            if (!clear && (this.target === '' || !Number.isInteger(value) || value < 400 || value > 1600)) {
                this.goalError = 'Enter a whole-number score between 400 and 1600, then save again.';
                this.goalInvalid = true;
                this.showCustomGoal();
                return;
            }
            this.saving = true;
            this.goalStatus = clear ? 'Clearing goal…' : 'Saving goal…';
            try {
                const data = await postGoal(endpoint, csrf, { target_score: value });
                if (data.target_score !== null && (!Number.isInteger(data.target_score) || data.target_score < 400 || data.target_score > 1600)) {
                    throw new Error('Unable to confirm your goal. Try saving again.');
                }
                this.savedGoal = data.target_score;
                this.target = data.target_score === null ? '' : String(data.target_score);
                if ('countdown' in data) {
                    this.countdown = data.countdown;
                }
                this.goalStatus = data.target_score === null ? 'Goal cleared.' : `Goal saved: ${data.target_score}.`;
            } catch (error) {
                this.goalStatus = '';
                if (error.status === 422) {
                    this.goalInvalid = true;
                    this.showCustomGoal();
                    this.goalError = 'Enter a whole-number score between 400 and 1600, then save again.';
                } else {
                    this.goalError = error instanceof TypeError
                        ? 'Unable to save your goal. Check your connection and try again.'
                        : error.message;
                }
            } finally {
                this.saving = false;
            }
        },
    };
}

export function progressGoal({ endpoint, csrf, targetScore = null, latestScore = null, examDate = '', countdown = null }) {
    return {
        target: targetScore === null ? '' : String(targetScore),
        savedTarget: targetScore,
        latestScore,
        examDate: examDate || '',
        savedExamDate: examDate || '',
        countdown,
        saving: false,
        saved: false,
        scoreInvalid: false,
        dateInvalid: false,
        error: '',
        status: '',
        get countdownLabel() {
            if (!this.countdown) return '';
            return this.countdown.state === 'past'
                ? `${this.countdown.text} · Update exam date`
                : this.countdown.text;
        },
        get goalReached() {
            return this.savedTarget !== null && this.latestScore !== null && this.latestScore >= this.savedTarget;
        },
        get goalGapText() {
            if (this.savedTarget === null || this.latestScore === null) return '';
            return this.goalReached ? 'Goal reached' : `${this.savedTarget - this.latestScore} pts to go`;
        },
        get goalProgressPct() {
            if (!this.savedTarget || this.latestScore === null) return 0;
            return Math.min(100, Math.round((this.latestScore / this.savedTarget) * 100));
        },
        async runSave(payload, onSuccess, onError = null) {
            this.error = '';
            this.status = '';
            this.scoreInvalid = false;
            this.dateInvalid = false;
            this.saving = true;
            try {
                const data = await postGoal(endpoint, csrf, payload);
                if ('countdown' in data) {
                    this.countdown = data.countdown;
                }
                onSuccess(data);
            } catch (err) {
                if (onError) onError();
                const firstError = err.data?.errors
                    ? Object.values(err.data.errors).flat().find(msg => typeof msg === 'string' && msg.length > 0)
                    : null;
                this.error = err instanceof TypeError
                    ? 'Check your connection and try again.'
                    : (firstError || err.message);
            } finally {
                this.saving = false;
            }
        },
        saveScore() {
            if (this.saving) return;
            const raw = String(this.target).trim();
            const val = Number(raw);
            if (raw === '' || !Number.isInteger(val) || val < 400 || val > 1600) {
                this.scoreInvalid = true;
                this.error = 'Score must be a whole number from 400 to 1600.';
                return;
            }
            return this.runSave(
                { target_score: val },
                (data) => {
                    this.savedTarget = data.target_score;
                    this.target = data.target_score === null ? '' : String(data.target_score);
                    this.saved = true;
                    this.status = data.target_score !== null ? `Target score saved: ${data.target_score}.` : 'Target score cleared.';
                    if (typeof window !== 'undefined' && window.ProgressCharts && window.PROGRESS_CHARTS_CONFIG) {
                        window.PROGRESS_CHARTS_CONFIG.trend.targetScore = data.target_score;
                        window.ProgressCharts.init(window.PROGRESS_CHARTS_CONFIG);
                    }
                    setTimeout(() => { this.saved = false; }, 2500);
                },
                () => { this.scoreInvalid = true; }
            );
        },
        saveExamDate(nextDate) {
            if (this.saving) return;
            const normalized = nextDate === null || String(nextDate).trim() === '' ? null : String(nextDate).trim();
            return this.runSave(
                { target_exam_date: normalized },
                (data) => {
                    this.savedExamDate = data.target_exam_date || '';
                    this.examDate = this.savedExamDate;
                    this.status = this.savedExamDate ? 'Exam date saved.' : 'Exam date cleared.';
                },
                () => {
                    this.examDate = this.savedExamDate;
                    this.dateInvalid = true;
                }
            );
        },
    };
}
