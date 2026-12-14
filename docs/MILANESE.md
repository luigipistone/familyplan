# Imparèm el milanés — stato reale e prosecuzione

**PR di lavoro, non pronta per il merge o per l’attivazione in produzione.**
La piattaforma è implementata e testabile; **il corso didattico richiesto non è
completo e non è pronto all’uso**. Non sono state create 120 lezioni vuote, né
esercizi seriali o varianti artificiali per raggiungere i numeri richiesti.
Nessun merge/deploy o modifica di utenti/configurazioni/dati di produzione è
stato eseguito. Il branch è `codex/imparem-milanese`.

## Blocco della ricerca linguistica

La rete Cloud consente GitHub e i repository di pacchetti. Le richieste effettive
verso `it.wikisource.org`, `www.filologico.it` e `archive.org` hanno ricevuto
`Tunnel connection failed: 403 Forbidden`. La richiesta di aggiungere i domini
necessari tramite `cloud_environment.request_changes` è stata rifiutata con
«The owner did not approve the change. No settings changed.» Nessun aggiramento
delle restrizioni è stato utilizzato.

Per proseguire occorre consentire la consultazione delle fonti originali nelle
impostazioni dell’ambiente Cloud. Domini prioritari: `it.wikisource.org`,
`it.wiktionary.org`, `archive.org` e sottodomini per i facsimili,
`filologico.it` / `www.filologico.it`. Verificare poi i domini effettivi degli
editori e degli archivi senza inventare indirizzi o diritti d’uso. Non occorrono
API AI o servizi a pagamento. È un requisito di ricerca, non una richiesta
all’utente di produrre lezioni o traduzioni.

### Consultazione effettiva

È stato consultato il progetto pubblico
[cherubini-digital-edition](https://github.com/krishnapilato/cherubini-digital-edition),
compresi README, LICENSE e `data/cherubini.json`. Revisione verificata:
`77d89697360410fb50624d27996f2d37fe8714c4`.
SHA-256 del JSON consultato:
`202003a59a280838c35d4dc4c326a859b9df9038a71c8ea7c83f6d32d085998a`.

Si tratta di 2.307 voci **tecniche storiche**, selezione e trascrizione di Stefano
Pilato dal Cherubini (1839–1856), edizione software di Khova Krishna Pilato.
La licenza del software è proprietaria: **nessun codice, grafica, font o guida
sono stati riutilizzati**. L’originale storico è in pubblico dominio; non si è
copiata integralmente la selezione o la trascrizione digitale. Il catalogo
contiene soltanto 44 equivalenze lessicali fattuali, scelte individualmente e
riconducibili all’identificatore del lemma, senza definizioni estese. Un solo
breve esempio attestato: «Tornà a caregà» / «Ricaricare», lemma 32578.

Questo repertorio non è un dizionario generale né una prova dell’uso milanese
cittadino contemporaneo. Per esempio, la voce «Acqua» ha nella selezione un
significato specifico legato alla pioggia: estrarre automaticamente le prime
traduzioni produrrebbe materiale didattico ingannevole. Non è stato fatto.

Fonti **ancora da consultare**, non citate come consultate: facsimili originali
Cherubini; Arrighi; Angiolini; materiali del Circolo Filologico Milanese; opere
di Carlo Porta e Delio Tessa nelle rispettive edizioni; Andeghee di Elena Paredi;
grammatiche cittadine e archivi fonetici. Verificare per ogni edizione testo,
provenienza e licenza. Nessuna registrazione audio è stata reperita e validata:
non significa che non esistano registrazioni utilizzabili.

## Conteggi effettivi dei contenuti versionati

| Contenuto | Incluso | Obiettivo richiesto |
| --- | ---: | ---: |
| Voci di riferimento storico | 44 | Non sostituiscono il lessico del corso |
| Vocaboli del corso moderno validati | 0 | 1.000 |
| Unità didattiche pubblicate | 0 | 12 |
| Lezioni complete | 0 | 120 |
| Esercizi didattici | 0 | 1.500 |
| Test di unità | 0 | 12 |
| Schede grammaticali | 0 | 40 |
| Modi di dire e proverbi | 0 | 100 |
| Dialoghi | 0 | 50 |
| Audio autentici integrati | 0 | Solo se legalmente verificati |

I dati sintetici nei test e nel database SQLite isolato del browser sono
**esclusivamente fixture tecniche**: non sono contenuti milanesi e non entrano
in questi conteggi. Non copiarli nel catalogo o in produzione.

## Architettura implementata

- Route `/impara-milanese`, accanto al traduttore, con componente Vue caricata
  tramite il sistema `mountVueApps`/`unmountVueApps` esistente. Nessun reload
  della shell richiesto dalla navigazione interna.
- Gate `learn-milanese`: login, profilo attivo, permesso dedicato
  `can_learn_milanese` e nome personale configurato `Luigi`. Anche un altro
  amministratore riceve 403. Il permesso non è mass-assignable e nasce disattivato.
- Comando esplicito `milanese:grant-owner`: richiede un solo profilo attivo con il
  nome configurato, revoca altre assegnazioni di questo specifico permesso e lo
  abilita al solo destinatario. **Non viene eseguito dal deploy né è stato
  eseguito su dati reali.** L’attivazione sarà da valutare alla pubblicazione del
  corso completo, senza chiedere all’utente di compilare materiali didattici.
- Tabelle: contenuti versionati, profilo di studio, progressi per contenuto,
  sessioni persistenti e attività giornaliera. Chiavi esterne/composite e indici
  compatibili con MySQL; sviluppo e test solo SQLite sintetico.
- Correzione interamente lato server. Le risposte attese non sono inviate prima
  del tentativo. Ogni sessione conserva una copia delle domande e della lezione:
  aggiornamenti o ritiro di contenuti non cambiano una sessione già iniziata.
- Invio sequenziale con transazione e lock: una risposta reinviata non aggiunge
  tentativi o XP. Solo il proprietario può leggere e aggiornare la sessione.
- Sblocco progressivo con almeno 80% di risposte iniziali corrette. XP per la
  prima acquisizione, ripasso effettivamente dovuto e primo completamento, senza accumulare punti ripetendo
  richieste o lezioni già concluse.
- Ripasso: errori reinseriti nella stessa sessione, intervalli 1/3/7/15/30/60
  giorni di calendario (anche attraverso il cambio ora legale), padronanza e contatori separati per esercizi e vocaboli. La padronanza non aumenta ripetendo subito lo stesso vocabolo non ancora dovuto. Preferiti,
  ripasso quotidiano e ripasso degli errori. Nessun modello AI.
- Obiettivo 5/10/15/20 minuti, tempo attivo limitato dal tempo trascorso lato
  server, streak nel fuso Europe/Rome, XP/livelli, traguardi derivati, sfida
  giornaliera, calendario, precisione e progressi settimanali/mensili.
- Renderer per traduzione nelle due direzioni, scelta, completamento,
  ricostruzione con parole, abbinamenti, scrittura, vero/falso, errore,
  completamento dialogo, coniugazione e flashcard con richiamo scritto.
- Apostrofi tipografici, spazi, maiuscole, punteggiatura finale e Unicode NFC
  normalizzati. Accenti distintivi non cancellati indiscriminatamente: le forme
  alternative vanno indicate esplicitamente nei contenuti validati.
- Dashboard, dizionario bidirezionale, preferiti, grammatica/dialoghi/proverbi
  consultabili, statistiche, fonti e lezione immersiva con focus nativo del
  dialogo e blocco/ripristino dello scroll. Tema scuro da FamilyPlan e mascotte
  tram SVG originale, senza asset esterni o animazioni obbligatorie.
- Nessun microfono, TTS italiano spacciato per milanese, API AI, acquisto o
  servizio a pagamento. Il renderer audio è predisposto, ma nessun file è
  incluso: per aggiungerlo servono file verificati, attribuzione e licenza.

## Contenuti e importazione

Il catalogo è `resources/content/milanese/course.json`. Le 12 unità desiderate
sono conservate come piano editoriale nei metadati, **non come lezioni finte o
unità pubblicate**. Ogni record pubblicato deve avere fonte consultata e stato
di verifica; ogni lezione deve avere teoria, obiettivo, pronuncia, esempi,
vocaboli e 10–15 esercizi effettivi. ID stabili, niente duplicazioni di esercizi
per incrementare il conteggio. Le voci storiche sono marcate
`scope: historical-reference`, uso moderno e categoria grammaticale non validati (salvo indicazione esplicita nella voce), audio nullo.

`milanese:import` esegue un upsert transazionale e ritira i record rimossi senza
cancellare progressi o contenuti referenziati. L’importazione idempotente è
collegata al deploy dopo le migration **per una futura pubblicazione approvata**.
Non abilita permessi. `milanese:import --check` controlla solo l’integrità dei
record presenti e passa con il repertorio storico attuale. Non certifica che il
corso sia completo.

`milanese:verify-course` controlla i minimi quantitativi e la struttura per unità:
**deve terminare con codice 1 nello stato attuale**. Non rimuovere il controllo o
abbassare le soglie per farlo passare. Il report distingue il conteggio complessivo del dizionario dal conteggio del
corso: i 44 lemmi storici sono esclusi automaticamente dal minimo di 1.000
vocaboli del corso moderno.

## Verifiche e ripresa

Caricare i wrapper locali quando presenti:

```sh
source /workspace/.familyplan-cloud/env.sh
bash /workspace/.familyplan-cloud/test.sh --do-not-cache-result
npm run build
php artisan milanese:import --check
```

La suite verifica autenticazione/permessi, forme alternative e accenti,
importazione idempotente e ritiro senza perdita dei progressi, completezza e
duplicazioni, XP e sblocco, errori/reinserimento, intervalli del ripasso,
preferiti, obiettivi e snapshot persistenti durante aggiornamenti dei contenuti.

Le verifiche browser vengono eseguite su SQLite isolato sotto
`/workspace/artifacts/milanese/`, con utenti fittizi. Il server di prova usa la
porta 3000 con `artisan serve --no-reload`; non usare le porte riservate del
Cloud. Nessun file SQLite, cookie o password del browser va aggiunto a Git.

### Lavoro ancora necessario, prima di dichiarare il corso pronto

1. Sbloccare l’accesso alle fonti, consultarle realmente e registrare edizione,
   pagina/lemma, URL, licenza e ambito cittadino/storico per ogni materiale.
2. Definire grafia coerente del corso e gestione esplicita delle varianti,
   distinguendo lombardo generale, milanese cittadino e grafie storiche.
3. Scrivere e verificare tutte le 120 lezioni del piano richiesto, il lessico,
   esempi e pronuncia; produrre 1.500 esercizi non duplicati, 12 test, 40 schede,
   100 modi di dire e 50 dialoghi. Nessun contenuto da far compilare all’utente.
4. Rivedere sequenza, prerequisiti, ambiguità dei distrattori, alternative corrette
   e adeguatezza al principiante. La verifica automatica non sostituisce questa
   revisione linguistica.
5. Verificare eventuali registrazioni autentiche e licenze prima di integrarle.
6. Eseguire `milanese:verify-course`, test e browser su contenuti didattici reali;
   rivalutare anche statistiche per argomento, durata e calibrazione degli XP.
7. Solo dopo revisione della PR e autorizzazione del proprietario, valutare
   merge/deploy e abilitazione del profilo Luigi. Non eseguirli autonomamente.

### Esiti delle verifiche di questa implementazione

- PHPUnit: 52 test complessivi, inclusi 10 test dedicati al modulo; tutti passati.
- Build Vite di produzione passata, componente Vue caricato separatamente.
- Browser Chromium headless, desktop e telefono: navigazione AJAX, ricerca
  bilingue, preferiti persistenti, tema scuro, dimensioni e assenza di errori JS.
- Fixture sintetica separata: eseguiti tutti i 12 renderer, correzione,
  interruzione di rete e ritentativo, ripresa dopo reload, punteggio/sblocco,
  riepilogo, chiusura del dialogo e pulizia dello scroll dopo navigazione AJAX.
- Test automatici del ripasso fino a 60 giorni e attraverso il cambio d’ora.
- `milanese:verify-course`: fallimento atteso, mancano i contenuti del corso.
- Nessuna verifica linguistica del corso moderno è stata dichiarata completata.
