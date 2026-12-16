<script setup>
import {
  ref,
  computed,
  watch,
  onMounted,
  onBeforeUnmount,
  nextTick,
} from "vue";
const props = defineProps({ baseUrl: { type: String, required: true } });
const state = ref(null),
  tab = ref("course"),
  query = ref(""),
  favorites = ref(false),
  rows = ref([]),
  page = ref(1),
  lastPage = ref(1);
const busy = ref(false),
  error = ref(""),
  session = ref(null),
  intro = ref(false),
  answer = ref(""),
  selected = ref([]),
  pairAnswers = ref({}),
  feedback = ref(null),
  lessonDialog = ref(null);
const tabs = [
  ["course", "🚋", "Percorso"],
  ["vocabulary", "📖", "Dizionario"],
  ["grammar", "✍️", "Grammatica"],
  ["dialogue", "💬", "Dialoghi"],
  ["idiom", "☀️", "Modi di dire"],
  ["stats", "📊", "Progressi"],
  ["sources", "🔎", "Fonti"],
];
const requestScope = new AbortController();
let searchTimer = null,
  sequence = 0,
  activeSeconds = 0,
  timer = null;
const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
const current = computed(() => session.value?.exercise);
const nextLesson = computed(() =>
  state.value?.lessons.find((lesson) => lesson.unlocked && !lesson.completed),
);
const courseUnits = computed(() => {
  const units = new Map();
  for (const lesson of state.value?.lessons || []) {
    if (!units.has(lesson.unit_id)) {
      units.set(lesson.unit_id, {
        title: state.value.unit_titles?.[lesson.unit_id],
        lessons: [],
        completed: 0,
      });
    }
    const unit = units.get(lesson.unit_id);
    unit.lessons.push(lesson);
    if (lesson.completed) unit.completed++;
  }
  return units;
});
const hasOptions = computed(
  () => current.value?.options?.length || current.value?.type === "boolean",
);
const options = computed(() =>
  current.value?.type === "boolean"
    ? ["true", "false"]
    : current.value?.options || [],
);
const badgeCount = computed(
  () => state.value?.badges.filter((b) => b.earned).length || 0,
);
const canCheck = computed(() =>
  current.value?.type === "pairs"
    ? Object.keys(pairAnswers.value).length ===
      (current.value?.pairs?.length || 0)
    : current.value?.type === "order"
      ? selected.value.length > 0
      : answer.value !== "",
);
const dailyProgress = computed(() =>
  state.value
    ? Math.min(
        100,
        Math.round(
          (state.value.today.seconds / (state.value.profile.daily_goal * 60)) *
            100,
        ),
      )
    : 0,
);
async function api(path, method = "GET", body) {
  let response;
  try {
    response = await fetch(props.baseUrl + path, {
      method,
      signal: requestScope.signal,
      credentials: "same-origin",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-CSRF-TOKEN": csrf,
        "X-Requested-With": "XMLHttpRequest",
      },
      ...(body ? { body: JSON.stringify(body) } : {}),
    });
  } catch (caught) {
    if (caught.name === "AbortError") throw caught;
    throw new Error(
      "Connessione non disponibile. Riprova: la sessione resta conservata.",
    );
  }
  const result = await response.json().catch(() => ({}));
  if (!response.ok)
    throw new Error(
      response.status === 419
        ? "La sessione di accesso è scaduta: ricarica FamilyPlan."
        : result.message ||
            "Non riesco a collegarmi. Riprova senza chiudere la lezione.",
    );
  return result;
}
async function guarded(fn) {
  if (busy.value) return;
  busy.value = true;
  error.value = "";
  try {
    await fn();
  } catch (e) {
    if (e.name !== "AbortError") error.value = e.message;
  } finally {
    busy.value = false;
  }
}
async function refresh() {
  state.value = await api("/dati");
}
const catalogLoading = ref(false);
const sectionStart = ref(null);
function selectTab(key) {
  tab.value = key;
  page.value = 1;
  query.value = "";
  favorites.value = false;
}
function revealSection() {
  const marker = sectionStart.value;
  if (marker && marker.getBoundingClientRect().top < 150)
    marker.scrollIntoView({ block: "start", behavior: "instant" });
}
async function catalog() {
  const currentSequence = ++sequence;
  if (!["vocabulary", "grammar", "dialogue", "idiom"].includes(tab.value))
    return;
  catalogLoading.value = true;
  error.value = "";
  try {
    const result = await api(
      "/catalogo?" +
        new URLSearchParams({
          kind: tab.value,
          q: query.value,
          page: page.value,
          favorites: favorites.value ? "1" : "0",
        }),
    );
    if (currentSequence !== sequence) return;
    if (page.value > result.last_page) {
      page.value = result.last_page;
      return;
    }
    rows.value = result.data;
    lastPage.value = result.last_page;
  } catch (e) {
    if (currentSequence === sequence && e.name !== "AbortError")
      error.value = e.message;
  } finally {
    if (currentSequence === sequence) catalogLoading.value = false;
  }
}
watch(
  [tab, page, favorites, query],
  ([key, n, only, q], [prev, oldPage, oldOnly, oldQ]) => {
    clearTimeout(searchTimer);
    // Invalidate pending results immediately, including during the debounce.
    ++sequence;
    rows.value = [];
    error.value = "";
    if (key !== prev || n !== oldPage) revealSection();
    if (only !== oldOnly && n !== 1) {
      page.value = 1;
      return;
    }
    if (q !== oldQ && key === prev) {
      catalogLoading.value = true;
      searchTimer = setTimeout(() => {
        if (page.value === 1) catalog();
        else page.value = 1;
      }, 250);
    } else catalog();
  },
);
function focusLessonStep() {
  const dialog = lessonDialog.value;
  if (!dialog?.open) return;
  dialog.querySelector("h1")?.focus({ preventScroll: true });
  dialog.scrollTop = 0;
}
watch([session, intro, feedback], focusLessonStep, { flush: "post" });
async function showSession(value) {
  session.value = value;
  intro.value = !!value.lesson && value.position === 0;
  answer.value = "";
  selected.value = [];
  pairAnswers.value = {};
  feedback.value = null;
  activeSeconds = 0;
  await nextTick();
  if (!lessonDialog.value.open) lessonDialog.value.showModal();
  document.body.classList.add("mi-studying");
  focusLessonStep();
}
async function start(id = null, errorsOnly = false) {
  await guarded(async () =>
    showSession(
      await api("/sessioni", "POST", {
        lesson_id: id,
        errors_only: errorsOnly,
      }),
    ),
  );
}
async function resume() {
  await guarded(async () =>
    showSession(await api("/sessioni/" + state.value.active_session)),
  );
}
function resetAnswer() {
  answer.value = "";
  selected.value = [];
  pairAnswers.value = {};
  activeSeconds = 0;
}
async function check(reveal = false) {
  if (!canCheck.value && !reveal) return;
  await guarded(async () => {
    let value = reveal ? "__non_ricordo__" : answer.value;
    if (current.value.type === "order" && !reveal)
      value = selected.value.map((i) => current.value.tokens[i]);
    if (current.value.type === "pairs" && !reveal) value = pairAnswers.value;
    const result = await api(
      "/sessioni/" + session.value.id + "/risposte",
      "POST",
      {
        position: session.value.position,
        answer: value,
        active_seconds: Math.min(120, activeSeconds),
      },
    );
    feedback.value = result.feedback;
    session.value = result.session;
    resetAnswer();
  });
}
function next() {
  feedback.value = null;
  resetAnswer();
}
async function closeLesson() {
  if (busy.value) return;
  lessonDialog.value?.close();
  session.value = null;
  feedback.value = null;
  document.body.classList.remove("mi-studying");
  await guarded(refresh);
}
async function preference(event) {
  await guarded(async () => {
    await api("/preferenze", "PATCH", {
      daily_goal: Number(event.target.value),
    });
    await refresh();
  });
}
async function favorite(row) {
  await guarded(async () => {
    await api("/preferiti/" + encodeURIComponent(row.id), "PUT", {
      favorite: !row.favorite,
    });
    row.favorite = !row.favorite;
    if (favorites.value && !row.favorite) await catalog();
  });
}
function chooseToken(i) {
  selected.value.push(i);
}
function removeToken(position) {
  selected.value.splice(position, 1);
}
const accepted = computed(() => {
  const a = feedback.value?.accepted;
  if (!a) return "";
  return a
    .map((v) =>
      typeof v === "object"
        ? Object.entries(v)
            .map(([k, a]) => k + " → " + a)
            .join("; ")
        : v === "true"
          ? "Vero"
          : v === "false"
            ? "Falso"
            : v,
    )
    .join(" / ");
});
onMounted(() => {
  guarded(refresh);
  timer = setInterval(() => {
    if (
      session.value &&
      !document.hidden &&
      !busy.value &&
      !feedback.value &&
      !session.value.completed
    )
      activeSeconds++;
  }, 1000);
});
onBeforeUnmount(() => {
  requestScope.abort();
  clearTimeout(searchTimer);
  clearInterval(timer);
  lessonDialog.value?.close();
  document.body.classList.remove("mi-studying");
});
</script>

<template>
  <section class="mi-app" aria-label="Imparèm el milanés">
    <header class="mi-hero">
      <div>
        <p class="mi-eyebrow">IL TUO PICCOLO VIAGGIO A MILANO</p>
        <h1>Imparèm<br /><em>el milanés.</em></h1>
        <p>
          Una fermata alla volta. Parole, ascolto delle fonti e piccole
          scoperte.
        </p>
      </div>
      <svg
        class="mi-tram"
        viewBox="0 0 220 200"
        role="img"
        aria-label="Gigi, il tram sorridente del corso"
      >
        <path
          d="M66 31h86m-65 0 18-21h32l-7 21"
          fill="none"
          stroke="currentColor"
          stroke-width="6"
          stroke-linecap="round"
        />
        <rect
          x="49"
          y="34"
          width="124"
          height="139"
          rx="25"
          fill="#dca447"
          stroke="currentColor"
          stroke-width="5"
        />
        <rect x="63" y="52" width="96" height="58" rx="12" fill="#d7eee5" />
        <path d="M111 53v56" stroke="#365d4d" stroke-width="5" />
        <rect x="63" y="118" width="96" height="39" rx="13" fill="#f7e7b9" />
        <circle cx="82" cy="132" r="5" fill="#294e40" />
        <circle cx="140" cy="132" r="5" fill="#294e40" />
        <path
          d="M99 142q12 12 24 0"
          fill="none"
          stroke="#294e40"
          stroke-width="4"
          stroke-linecap="round"
        />
        <path
          d="m68 174-15 17m101-17 15 17m-114-2h112"
          fill="none"
          stroke="currentColor"
          stroke-width="6"
          stroke-linecap="round"
        />
      </svg>
    </header>
    <p v-if="error" class="mi-alert" role="alert">{{ error }}</p>
    <p v-if="!state && !error" class="mi-loading" role="status">
      Apro il tuo quaderno…
    </p>
    <template v-if="state">
      <div class="mi-metrics">
        <span
          ><b>✦ {{ state.profile.xp }}</b> XP · Livello
          {{ state.profile.level }}</span
        ><span
          ><b>🌱 {{ state.profile.streak }}</b> giorni di seguito</span
        ><span
          ><b>🏅 {{ badgeCount }}</b> traguardi</span
        >
      </div>
      <nav class="mi-tabs" aria-label="Sezioni del corso">
        <button
          v-for="[key, icon, label] in tabs"
          :key="key"
          :aria-pressed="tab === key"
          @click="selectTab(key)"
        >
          <span aria-hidden="true">{{ icon }}</span> {{ label }}
        </button>
      </nav>
      <div ref="sectionStart" class="mi-section-start"></div>
      <div v-if="tab === 'course'" class="mi-course">
        <aside v-if="!state.catalog.ready" class="mi-editorial">
          <strong>Il corso completo non è ancora pronto.</strong>
          <p>
            Le fonti per il milanese cittadino e il materiale didattico devono
            ancora essere verificati. Non mostriamo lezioni vuote o contenuti
            inventati. Nel dizionario trovi
            {{ state.catalog.counts.vocabulary || 0 }} equivalenze storiche,
            chiaramente distinte dall’uso contemporaneo.
          </p>
        </aside>
        <section class="mi-daily">
          <div>
            <h2>Una piccola abitudine</h2>
            <p>
              {{ Math.floor(state.today.seconds / 60) }} minuti oggi · Obiettivo
              {{ state.profile.daily_goal }} minuti
            </p>
            <progress
              :value="dailyProgress"
              max="100"
              aria-label="Obiettivo giornaliero"
            ></progress>
          </div>
          <label
            >Il tuo ritmo<select
              :value="state.profile.daily_goal"
              :disabled="busy"
              @change="preference"
            >
              <option v-for="n in [5, 10, 15, 20]" :key="n" :value="n">
                {{ n }} minuti
              </option>
            </select></label
          >
        </section>
        <div class="mi-buttons">
          <button
            v-if="state.active_session"
            class="mi-primary"
            :disabled="busy"
            @click="resume"
          >
            Riprendi la lezione</button
          ><button
            v-else-if="nextLesson"
            class="mi-primary"
            :disabled="busy"
            @click="start(nextLesson.id)"
          >
            {{ state.stats.completed ? "Continua" : "Inizia" }} · {{ nextLesson.title }}
          </button>
          <button :disabled="busy || !state.due" @click="start()">
            Ripasso quotidiano · {{ state.due }}</button
          ><button
            :disabled="busy || !state.difficult.length"
            @click="start(null, true)"
          >
            Ripassa gli errori
          </button>
        </div>
        <details
          v-for="([id, unit], index) in courseUnits"
          :key="id"
          class="mi-unit"
          :open="id === nextLesson?.unit_id"
        >
          <summary>
            <span>Unità {{ index + 1 }} · {{ unit.completed }}/{{ unit.lessons.length }} attività</span>
            <strong>{{ unit.title }}</strong>
          </summary>
          <ol class="mi-path">
            <li v-for="(lesson, i) in unit.lessons" :key="lesson.id">
              <span
                class="mi-stop"
                :class="{ done: lesson.completed, locked: !lesson.unlocked }"
                >{{
                  lesson.completed ? "✓" : lesson.unlocked ? i + 1 : "🔒"
                }}</span
              >
              <div>
                <small>{{
                  lesson.unit_test ? "TEST DI UNITÀ" : "FERMATA " + (i + 1)
                }}</small>
                <h3>{{ lesson.title }}</h3>
                <p>{{ lesson.objective }}</p>
                <button
                  :disabled="!lesson.unlocked || busy"
                  @click="start(lesson.id)"
                >
                  {{ lesson.completed ? "Ripeti la lezione" : "Partiamo" }}
                </button>
              </div>
            </li>
          </ol>
        </details>
        <section class="mi-panel">
          <h2>La sfida di oggi</h2>
          <p>
            {{ Math.min(5, state.today.correct) }} / 5 risposte corrette. Una
            piccola occasione per riprendere le parole studiate, senza
            classifiche né vite da acquistare.
          </p>
        </section>
      </div>
      <section
        v-else-if="['vocabulary', 'grammar', 'dialogue', 'idiom'].includes(tab)"
        class="mi-reference"
      >
        <div class="mi-search">
          <label
            >Cerca
            {{
              tab === "vocabulary"
                ? "in italiano o in milanese"
                : "un argomento"
            }}<input
              v-model="query"
              type="search"
              placeholder="Scrivi una parola…"
              maxlength="100" /></label
          ><label v-if="tab === 'vocabulary'" class="mi-checkbox"
            ><input type="checkbox" v-model="favorites" /> Solo preferiti</label
          >
        </div>
        <p v-if="catalogLoading" role="status">Cerco nel catalogo…</p>
        <p v-else-if="!rows.length && !error" class="mi-panel">
          Nessun contenuto verificato disponibile per questa ricerca.
        </p>
        <article v-for="row in rows" :key="row.id" class="mi-entry">
          <div class="mi-entry-heading">
            <h2>{{ row.body.milanese || row.body.title }}</h2>
            <button
              v-if="tab === 'vocabulary'"
              :aria-pressed="row.favorite"
              :aria-label="
                row.favorite ? 'Rimuovi dai preferiti' : 'Aggiungi ai preferiti'
              "
              :disabled="busy"
              @click="favorite(row)"
            >
              {{ row.favorite ? "★" : "☆" }}
            </button>
          </div>
          <h3 v-if="row.body.italian">{{ row.body.italian }}</h3>
          <span class="mi-tag">{{
            row.body.category || row.body.register
          }}</span><span v-if="row.body.register" class="mi-tag">{{
            row.body.register
          }}</span>
          <p>{{ row.body.usage_note || row.body.text }}</p>
          <p v-if="row.body.pronunciation">
            <b>Pronuncia:</b> {{ row.body.pronunciation }}
          </p>
          <p v-if="row.body.variants?.length">
            <b>Varianti ammesse:</b> {{ row.body.variants.join(", ") }}
          </p>
          <blockquote v-for="(example, n) in row.body.examples || []" :key="n">
            {{ example.milanese }}<br /><span>{{ example.italian }}</span>
          </blockquote>
          <div v-for="(line, n) in row.body.lines || []" :key="n">
            <b>{{ line.speaker }}:</b> {{ line.milanese }}
            <p>{{ line.italian }}</p>
          </div>
          <audio
            v-if="row.body.audio?.url"
            :src="row.body.audio.url"
            controls
            preload="none"
          ></audio
          ><small v-if="row.body.source_locator"
            >Fonte: {{ row.body.source_locator }} ·
            <button @click="selectTab('sources')">Vedi le fonti</button></small
          ><small v-if="row.mastery">Padronanza: {{ row.mastery }} / 6</small>
        </article>
        <div
          v-if="!catalogLoading && lastPage > 1 && rows.length"
          class="mi-pagination"
        >
          <button :disabled="page === 1" @click="page--">← Indietro</button
          ><span>{{ page }} / {{ lastPage }}</span
          ><button :disabled="page >= lastPage" @click="page++">
            Avanti →
          </button>
        </div>
      </section>
      <section v-else-if="tab === 'stats'">
        <div class="mi-stat-grid">
          <article
            v-for="[label, value] in [
              ['Attività disponibili completate', state.stats.completion + '%'],
              ['Vocaboli appresi', state.stats.words],
              ['Vocaboli consolidati', state.stats.consolidated],
              ['Precisione', state.stats.accuracy + '%'],
              ['Minuti di studio', Math.floor(state.stats.seconds / 60)],
              ['Record giorni', state.profile.longest_streak],
              [
                'Minuti questa settimana',
                Math.floor(state.stats.week_seconds / 60),
              ],
              [
                'Minuti questo mese',
                Math.floor(state.stats.month_seconds / 60),
              ],
            ]"
            :key="label"
            class="mi-panel"
          >
            <strong>{{ value }}</strong><span>{{ label }}</span>
          </article>
        </div>
        <section class="mi-panel">
          <h2>I tuoi traguardi</h2>
          <ul class="mi-badges">
            <li
              v-for="badge in state.badges"
              :key="badge.name"
              :class="{ earned: badge.earned }"
            >
              <span>{{ badge.icon }}</span>{{ badge.name }} ·
              {{ badge.earned ? "Raggiunto" : "Da scoprire" }}
            </li>
          </ul>
        </section>
        <section class="mi-panel">
          <h2>Calendario dello studio</h2>
          <div class="mi-calendar">
            <span
              v-for="day in [...state.activity].reverse()"
              :key="day.day"
              :title="day.day + ': ' + Math.floor(day.seconds / 60) + ' minuti'"
              >{{ day.day }}<b>{{ day.correct }} ✓</b></span
            >
            <p v-if="!state.activity.length">
              Il calendario si riempirà con le tue sessioni.
            </p>
          </div>
        </section>
        <section class="mi-panel">
          <h2>Dove riprovare con calma</h2>
          <p v-for="item in state.difficult" :key="item.id">
            {{ item.title }} · {{ item.errors }} tentativi da ripassare
          </p>
        </section>
      </section>
      <section v-else class="mi-panel">
        <h2>Da dove arrivano le parole</h2>
        <p>
          Le attestazioni storiche non certificano da sole l’uso cittadino
          contemporaneo. Le fonti non consultate sono indicate esplicitamente;
          non sono attribuite loro traduzioni o registrazioni.
        </p>
        <article
          v-for="source in state.sources"
          :key="source.id"
          class="mi-source"
        >
          <h3>{{ source.title }}</h3>
          <span class="mi-tag">{{
            source.consulted ? "Consultata" : "Da consultare"
          }}</span>
          <p>{{ source.note }}</p>
          <a
            v-if="source.url"
            :href="source.url"
            target="_blank"
            rel="noopener noreferrer"
            >Apri la fonte ↗</a
          >
        </article>
      </section>
    </template>
    <dialog ref="lessonDialog" class="mi-lesson" @cancel.prevent="closeLesson">
      <template v-if="session">
        <header class="mi-lesson-header">
          <button
            :disabled="busy"
            @click="closeLesson"
            aria-label="Chiudi e conserva la sessione"
          >
            ×</button
          ><progress
            :value="session.position"
            :max="session.total"
            aria-label="Avanzamento della lezione"
          ></progress
          ><span>{{ session.position }} / {{ session.total }}</span>
        </header>
        <div class="mi-lesson-body">
          <section v-if="intro">
            <p class="mi-eyebrow">PRIMA DI PARTIRE</p>
            <h1 tabindex="-1">{{ session.lesson.title }}</h1>
            <p class="mi-objective">{{ session.lesson.objective }}</p>
            <p>{{ session.lesson.theory }}</p>
            <template v-if="!session.lesson.unit_test">
              <section class="mi-panel">
                <h2>Le parole di questa fermata</h2>
                <p v-for="word in session.lesson.vocabulary" :key="word.milanese">
                  <b>{{ word.milanese }}</b> — {{ word.italian }}
                </p>
              </section>
              <blockquote
                v-for="(example, n) in session.lesson.examples"
                :key="n"
              >
                {{ example.milanese }}<br />{{ example.italian }}
              </blockquote>
              <p><b>Pronuncia:</b> {{ session.lesson.pronunciation }}</p>
            </template>
            <button class="mi-primary" @click="intro = false">
              Cominciamo
            </button>
          </section>
          <section
            v-else-if="feedback"
            class="mi-feedback"
            :class="feedback.correct ? 'is-correct' : 'is-review'"
            aria-live="polite"
          >
            <span class="mi-feedback-icon">{{
              feedback.correct ? "✨" : "🌱"
            }}</span>
            <h1 tabindex="-1">
              {{
                feedback.correct
                  ? "Un passo avanti!"
                  : "Una parola da ritrovare."
              }}
            </h1>
            <p>{{ feedback.explanation }}</p>
            <p><b>Risposta:</b> {{ accepted }}</p>
            <p v-if="feedback.xp">+{{ feedback.xp }} XP</p>
            <button class="mi-primary" @click="next">
              {{ session.completed ? "Vedi il riepilogo" : "Continua" }}
            </button>
          </section>
          <section v-else-if="session.completed" class="mi-completion">
            <span class="mi-feedback-icon">🚋</span>
            <p class="mi-eyebrow">
              {{ session.lesson?.unit_test ? "TEST FINALE" : "RISULTATO" }}
            </p>
            <h1 tabindex="-1" v-if="session.lesson?.unit_test">
              {{ session.passed ? "Test superato" : "Test da riprovare" }}
            </h1>
            <h1 tabindex="-1" v-else>
              {{
                session.passed
                  ? "Hai fatto strada!"
                  : "Ripartiamo da ciò che hai scoperto."
              }}
            </h1>
            <p>
              {{ session.score }}% di risposte corrette al primo tentativo ·
              {{ session.xp }} XP
            </p>
            <p>
              {{
                session.lesson?.summary ||
                "Le prossime date di ripasso sono state aggiornate."
              }}
            </p>
            <p v-if="!session.passed && session.lesson?.unit_test">
              Per superare il test serve almeno l’80%. Puoi riprovare senza
              perdere i progressi.
            </p>
            <p v-else-if="!session.passed">
              Per sbloccare la fermata successiva serve almeno l’80%. Puoi
              riprovare senza perdere i progressi.
            </p>
            <button class="mi-primary" @click="closeLesson">
              Torna al percorso
            </button>
          </section>
          <section v-else-if="current" class="mi-question">
            <p class="mi-eyebrow">
              {{ current.instruction || "OSSERVA, SCEGLI, RIPROVA" }}
            </p>
            <h1 tabindex="-1">{{ current.prompt }}</h1>
            <p v-if="current.context">{{ current.context }}</p>
            <audio
              v-if="current.audio?.url"
              :src="current.audio.url"
              controls
              preload="none"
            ></audio>
            <div v-if="hasOptions" class="mi-options">
              <button
                v-for="option in options"
                :key="option"
                :aria-pressed="answer === option"
                :disabled="busy"
                @click="answer = option"
              >
                {{
                  option === "true"
                    ? "Vero"
                    : option === "false"
                      ? "Falso"
                      : option
                }}
              </button>
            </div>
            <template v-else-if="current.type === 'order'"
              ><div class="mi-token-answer" aria-label="La tua frase">
                <button
                  v-for="(index, n) in selected"
                  :key="n"
                  @click="removeToken(n)"
                >
                  {{ current.tokens[index] }} ×
                </button>
              </div>
              <div class="mi-tokens">
                <button
                  v-for="(token, index) in current.tokens"
                  :key="index"
                  :disabled="selected.includes(index) || busy"
                  @click="chooseToken(index)"
                >
                  {{ token }}
                </button>
              </div></template
            >
            <div v-else-if="current.type === 'pairs'" class="mi-pairs">
              <label v-for="pair in current.pairs" :key="pair.left"
                >{{ pair.left
                }}<select v-model="pairAnswers[pair.left]" :disabled="busy">
                  <option disabled value="">Scegli una coppia</option>
                  <option v-for="right in current.right_options" :key="right">
                    {{ right }}
                  </option>
                </select></label
              >
            </div>
            <label v-else class="mi-write"
              >La tua risposta<input
                v-model="answer"
                :disabled="busy"
                autocomplete="off"
                autocapitalize="off"
                spellcheck="false"
                maxlength="1000"
                @keydown.enter.prevent="check()"
            /></label>
            <p v-if="error" class="mi-alert" role="alert">{{ error }}</p>
            <div class="mi-check">
              <button
                class="mi-primary"
                :disabled="busy || !canCheck"
                @click="check()"
              >
                {{ busy ? "Controllo…" : "Controlla" }}</button><button
                :disabled="busy"
                @click="check(true)"
              >
                Non ricordo, mostrami
              </button>
            </div>
          </section>
        </div>
      </template>
    </dialog>
  </section>
</template>

<style>
.mi-studying {
  overflow: hidden !important;
}
.mi-app {
  --mi-green: #315f49;
  --mi-gold: #dca447;
  max-width: 1100px;
  margin: auto;
  color: var(--text);
  font-family: inherit;
}
.mi-hero {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 24px;
  padding: clamp(24px, 5vw, 52px);
  border: 1px solid var(--line);
  border-radius: 30px;
  background: linear-gradient(
    115deg,
    var(--surface),
    color-mix(in srgb, var(--surface) 85%, #dca447 15%)
  );
  margin-bottom: 20px;
}
.mi-eyebrow {
  font-size: 11px !important;
  letter-spacing: 0.14em;
  font-weight: 800;
  color: var(--muted);
  margin: 0 0 14px;
}
.mi-hero h1 {
  font-size: clamp(38px, 6vw, 68px);
  line-height: 1.04;
  letter-spacing: -2px;
  margin: 0 0 20px;
  font-weight: 800;
}
.mi-hero h1 em {
  font-family: Georgia, serif;
  font-weight: 400;
}
.mi-hero p:last-child {
  max-width: 430px;
  line-height: 1.6;
  color: var(--muted);
  margin: 0;
}
.mi-tram {
  height: auto;
  max-height: none;
  display: block;
  width: clamp(110px, 22vw, 230px);
  flex-shrink: 0;
  color: #315b48;
  transform: rotate(5deg);
}
.mi-metrics {
  display: flex;
  gap: 14px;
  justify-content: space-between;
  flex-wrap: wrap;
  padding: 16px 8px;
  color: var(--muted);
  font-size: 14px;
}
.mi-metrics b {
  color: var(--text);
  margin-right: 5px;
}
.mi-tabs {
  display: flex;
  gap: 8px;
  overflow-x: auto;
  padding: 12px 0 18px;
  position: sticky;
  top: 65px;
  background: var(--bg);
  z-index: 2;
}
.mi-app button,
.mi-app select,
.mi-app input {
  font: inherit;
}
.mi-app button {
  min-height: 48px;
  cursor: pointer;
  border: 1px solid var(--line);
  border-radius: 14px;
  background: var(--surface);
  color: var(--text);
  font-weight: 700;
  padding: 12px 18px;
  box-shadow: none;
}
.mi-app button:hover {
  transform: none;
  border-color: #789f7f;
}
.mi-app button:disabled {
  opacity: 0.45;
  cursor: default;
}
.mi-tabs button {
  white-space: nowrap;
  flex-shrink: 0;
  font-size: 14px;
}
.mi-tabs button[aria-pressed="true"],
.mi-options button[aria-pressed="true"] {
  background: color-mix(in srgb, var(--surface) 75%, #73a97d 25%);
  border: 2px solid #6c9871;
}
.mi-primary {
  background: var(--mi-green) !important;
  color: #fff !important;
  border-color: var(--mi-green) !important;
  box-shadow: 0 3px 0 #204332 !important;
}
.mi-app button:focus-visible,
.mi-app input:focus-visible,
.mi-app select:focus-visible {
  outline: 3px solid #d59b3d;
  outline-offset: 3px;
}
.mi-panel,
.mi-entry,
.mi-daily,
.mi-editorial {
  padding: 24px;
  border: 1px solid var(--line);
  border-radius: 24px;
  background: var(--surface);
  margin: 14px 0;
}
.mi-panel h2,
.mi-daily h2 {
  margin: 0 0 12px;
  font-size: 23px;
  letter-spacing: -0.4px;
}
.mi-panel p,
.mi-entry p,
.mi-editorial p {
  line-height: 1.65;
  color: var(--muted);
}
.mi-editorial {
  border-left: 5px solid var(--mi-gold);
  background: color-mix(in srgb, var(--surface) 91%, #dca447 9%);
}
.mi-editorial p {
  margin-bottom: 0;
}
.mi-daily {
  display: flex;
  gap: 24px;
  align-items: center;
  justify-content: space-between;
}
.mi-daily > div {
  flex: 1;
}
.mi-app label {
  display: grid;
  gap: 9px;
  font-size: 14px;
  font-weight: 650;
}
.mi-app input,
.mi-app select {
  min-height: 48px;
  padding: 12px;
  border: 1px solid var(--line);
  border-radius: 12px;
  color: var(--text);
  background: var(--surface);
  width: 100%;
}
.mi-app progress {
  width: 100%;
  height: 13px;
  border: 0;
  border-radius: 20px;
  overflow: hidden;
  accent-color: #67976b;
}
.mi-app progress::-webkit-progress-bar {
  background: var(--line);
  border-radius: 20px;
}
.mi-app progress::-webkit-progress-value {
  background: #67976b;
  border-radius: 20px;
}
.mi-buttons {
  display: flex;
  gap: 12px;
  flex-wrap: wrap;
}
.mi-reference {
  min-height: calc(100dvh - 140px);
}
.mi-section-start {
  scroll-margin-top: 150px;
}
.mi-unit {
  margin: 14px 0;
  border: 1px solid var(--line);
  background: var(--surface);
  border-radius: 20px;
  padding: 0 20px;
}
.mi-unit summary {
  cursor: pointer;
  padding: 18px 0;
}
.mi-unit summary span {
  color: var(--muted);
  font-size: 14px;
}
.mi-unit summary strong {
  display: block;
  margin-top: 5px;
  font-size: 20px;
  line-height: 1.3;
}
.mi-unit[open] summary {
  border-bottom: 1px solid var(--line);
}
.mi-path {
  list-style: none;
  padding: 10px 0;
  margin: 0;
}
.mi-path li {
  display: flex;
  gap: 24px;
  position: relative;
  padding: 16px 0 32px;
}
.mi-path li:before {
  content: "";
  position: absolute;
  left: 34px;
  top: 80px;
  bottom: 0;
  border-left: 3px dashed var(--line);
}
.mi-path li:last-child:before {
  display: none;
}
.mi-stop {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  border-radius: 50%;
  width: 70px;
  height: 70px;
  background: #d7ad54;
  color: #214b3a;
  font-size: 25px;
  font-weight: 800;
  border-bottom: 5px solid #a87f31;
}
.mi-stop.done {
  background: #afcfac;
  border-color: #6b9567;
}
.mi-stop.locked {
  background: var(--line);
  border-color: var(--line);
}
.mi-path h3 {
  margin: 6px 0;
  font-size: 23px;
}
.mi-path p {
  color: var(--muted);
  line-height: 1.5;
}
.mi-path small {
  color: var(--muted);
  font-weight: 800;
  font-size: 11px;
  letter-spacing: 0.1em;
}
.mi-search {
  display: flex;
  gap: 20px;
  align-items: end;
  flex-wrap: wrap;
  margin: 15px 0;
}
.mi-search > label:first-child {
  flex: 1;
  min-width: 220px;
}
.mi-checkbox {
  display: flex !important;
  align-items: center;
  min-height: 48px;
}
.mi-checkbox input {
  width: 20px;
  min-height: 20px;
  height: 20px;
}
.mi-entry-heading {
  display: flex;
  justify-content: space-between;
  gap: 15px;
  align-items: center;
}
.mi-entry h2 {
  margin: 0;
  font-size: 28px;
}
.mi-entry h3 {
  margin: 4px 0 16px;
  font-weight: 500;
  color: var(--muted);
}
.mi-tag {
  display: inline-block;
  font-size: 12px;
  background: color-mix(in srgb, var(--surface) 80%, #c9ac70 20%);
  padding: 6px 10px;
  border-radius: 20px;
  margin: 0 6px 6px 0;
}
.mi-app blockquote {
  margin: 18px 0;
  padding: 16px 20px;
  border-left: 3px solid var(--mi-gold);
  line-height: 1.7;
  background: color-mix(in srgb, var(--surface) 94%, #dca447 6%);
  border-radius: 0 12px 12px 0;
}
.mi-entry small {
  display: block;
  color: var(--muted);
  line-height: 1.6;
  margin-top: 8px;
}
.mi-entry small button {
  font-size: 12px;
  padding: 5px 10px;
}
.mi-pagination {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-top: 20px;
}
.mi-stat-grid {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 14px;
}
.mi-stat-grid .mi-panel {
  margin: 0;
  display: grid;
  gap: 10px;
}
.mi-stat-grid strong {
  font-size: 28px;
}
.mi-stat-grid span {
  font-size: 13px;
  color: var(--muted);
}
.mi-badges {
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  list-style: none;
  padding: 0;
  gap: 16px;
}
.mi-badges li {
  padding: 16px;
  border: 1px solid var(--line);
  border-radius: 16px;
  color: var(--muted);
}
.mi-badges .earned {
  border-color: #86a775;
  color: var(--text);
}
.mi-badges span {
  font-size: 28px;
  display: block;
  margin-bottom: 8px;
}
.mi-calendar {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}
.mi-calendar span {
  border-radius: 12px;
  background: color-mix(in srgb, var(--surface) 80%, #72a078 20%);
  padding: 12px;
  font-size: 12px;
  display: grid;
  gap: 5px;
}
.mi-source {
  padding: 18px 0;
  border-top: 1px solid var(--line);
}
.mi-source p {
  font-size: 14px;
}
.mi-alert {
  padding: 16px;
  border-radius: 16px;
  background: #f9e3ce;
  color: #77421c;
  line-height: 1.5;
}
.mi-loading {
  text-align: center;
  padding: 40px;
}
.mi-lesson {
  position: fixed;
  inset: 0;
  width: 100vw;
  height: 100dvh;
  max-width: none;
  max-height: none;
  margin: 0;
  border: 0;
  border-radius: 0;
  background: var(--bg);
  color: var(--text);
  padding: max(16px, env(safe-area-inset-top))
    max(16px, env(safe-area-inset-right)) max(24px, env(safe-area-inset-bottom))
    max(16px, env(safe-area-inset-left));
  overflow: auto;
}
.mi-lesson::backdrop {
  background: var(--bg);
}
.mi-lesson-header {
  display: flex;
  gap: 18px;
  align-items: center;
  max-width: 850px;
  margin: 0 auto 30px;
}
.mi-lesson-header button {
  font-size: 25px;
  min-width: 48px;
}
.mi-lesson-header progress {
  flex: 1;
  min-width: 0;
}
.mi-lesson-header > span {
  font-size: 13px;
  white-space: nowrap;
}
.mi-lesson-body {
  max-width: 650px;
  margin: auto;
  padding: 12px 0 40px;
}
.mi-lesson-body h1 {
  font-size: clamp(27px, 4vw, 36px);
  line-height: 1.25;
  letter-spacing: -0.7px;
  margin: 12px 0 24px;
}
.mi-lesson-body p {
  font-size: 18px;
  line-height: 1.65;
}
.mi-options {
  display: grid;
  gap: 12px;
  margin: 26px 0;
}
.mi-options button {
  min-height: 62px;
  text-align: left;
  font-size: 19px;
  border-width: 2px;
}
.mi-write {
  margin: 28px 0;
}
.mi-write input {
  font-size: 22px;
  min-height: 65px;
}
.mi-check {
  margin-top: 32px;
  display: flex;
  gap: 12px;
  flex-wrap: wrap;
}
.mi-check button {
  min-height: 54px;
}
.mi-feedback,
.mi-completion {
  text-align: center;
  padding: 25px 0;
}
.mi-feedback-icon {
  font-size: 65px;
}
.is-correct h1 {
  color: #54865a;
}
.is-review h1 {
  color: #ad7c38;
}
.mi-token-answer {
  min-height: 90px;
  padding: 14px;
  border: 2px dashed var(--line);
  border-radius: 18px;
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}
.mi-tokens {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
  margin-top: 20px;
}
.mi-pairs {
  display: grid;
  gap: 18px;
  margin: 24px 0;
}
.mi-pairs label {
  font-size: 18px;
}
.mi-app audio {
  width: 100%;
  margin: 12px 0;
}
@media (max-width: 700px) {
  .mi-hero {
    padding: 25px 22px;
    gap: 4px;
  }
  .mi-tram {
    height: auto;
    max-height: none;
    display: block;
    width: 112px;
  }
  .mi-hero h1 {
    font-size: 38px;
  }
  .mi-hero p:last-child {
    font-size: 14px;
  }
  .mi-eyebrow {
    font-size: 9px !important;
  }
  .mi-metrics {
    gap: 12px;
    font-size: 12px;
    padding: 12px 3px;
  }
  .mi-tabs {
    top: 60px;
  }
  .mi-daily {
    align-items: stretch;
    flex-direction: column;
    gap: 14px;
  }
  .mi-daily label {
    display: flex;
    align-items: center;
    justify-content: space-between;
  }
  .mi-daily select {
    width: auto;
  }
  .mi-panel,
  .mi-entry,
  .mi-daily,
  .mi-editorial {
    padding: 20px;
  }
  .mi-stat-grid {
    grid-template-columns: repeat(2, 1fr);
  }
  .mi-path li {
    gap: 18px;
  }
  .mi-stop {
    width: 58px;
    height: 58px;
    font-size: 22px;
  }
  .mi-path li:before {
    left: 28px;
    top: 75px;
  }
  .mi-path h3 {
    font-size: 21px;
  }
  .mi-lesson-header {
    gap: 12px;
    margin-bottom: 18px;
  }
  .mi-check {
    flex-direction: column;
  }
  .mi-check button {
    width: 100%;
  }
  .mi-badges {
    grid-template-columns: 1fr;
  }
  .mi-hero h1 {
    letter-spacing: -1.3px;
  }
  .mi-buttons {
    flex-direction: column;
  }
}
.mi-lesson-body,
.mi-entry,
.mi-source {
  overflow-wrap: anywhere;
}
@media (max-width: 360px) {
  .mi-hero {
    padding: 22px 18px;
  }
  .mi-hero h1 {
    font-size: 34px;
  }
  .mi-tram {
    width: 86px;
  }
}
@media (prefers-reduced-motion: reduce) {
  .mi-app * {
    animation: none !important;
    transition: none !important;
  }
}
</style>
