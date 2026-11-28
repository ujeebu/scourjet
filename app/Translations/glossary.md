# ScourJet glossary: French and Spanish

The words the public pages use, so every page says the same thing the same way. English is the source: the catalogs
(`fr.yml`, `es.yml`) map each English text to its translation. When a word here changes, change it in every entry that
uses it (`php bin/l10n-check.php` lists the entries; the review page `bin/l10n-review.php` shows them side by side).

## Copy rules, every language

- Plain, factual, short. Say what the product does, nothing it does not do.
- Sentence case: only the first word of a sentence or heading and names take a capital.
- No em dash, no en dash, no spaced hyphen standing in for one: use a comma, a colon or a full stop.
- No exclamation mark (no `!`, no `¡`).
- Keep every placeholder (`{name}`), every plural argument (`{count, plural, ...}`) and every tag pair (`<signup>...</signup>`)
  of the English text. Plural branches: `one` and `other` (French and Spanish may add `many`, used for millions).
- French: "vous". Spanish: "tú" (customary in apps), neutral Spanish for Spain and Latin America.
- French typography: write a plain space before `:` `;` `?` and inside `« »`; the page turns it into the right no-break space
  (Typography). Apostrophe `’`. "le Web" with a capital W, "e-mail".
- Spanish: `¿...?` around every question, `«...»` for quotes, "la web" in lower case.

## Names that stay as they are

ScourJet, Ujeebu, ScourJet by Ujeebu (the email sender), ChatGPT, Gemini, Perplexity, Google, Maps, Jobs, News, GitHub,
CSV, XLSX, API, HTTP, MCP, PDF, OpenAlex, arXiv, TED. The label of a button on Ujeebu's own site stays in English, in quotes
(« Email me a code instead »), because that site is in English.

## Terms

| English | French | Spanish | Note |
|---|---|---|---|
| search (a ScourJet search) | recherche | búsqueda | |
| run (one execution of a search) | exécution | ejecución | "the search runs": l’exécution, se ejecuta |
| row | ligne | fila | |
| column | colonne | columna | |
| value | valeur | valor | |
| table | tableau | tabla | |
| dataset | jeu de données | conjunto de datos | |
| entity | entité | entidad | |
| request (what the person writes) | demande | petición | |
| source (the page a value came from) | source | fuente | |
| credits | crédits | créditos | |
| balance | solde | saldo | |
| plan (what a search will read, shown first) | plan | plan | |
| trial | essai | prueba | |
| top up | recharger | recargar | |
| cut (a row set aside, with its reason) | écarter, écartée | descartar, descartada | restore: rétablir / recuperar |
| keep (a row) | garder | conservar | |
| lead (an entry known from a mention) | piste | pista | |
| Find more (the button) | « Trouver plus » | «Buscar más» | the app's button takes the same words when the app is translated |
| examples | exemples | ejemplos | |
| AI chat assistant | assistant IA conversationnel | asistente de chat con IA | French headlines may say "chatbot"; never "chat" alone in French |
| AI agent | agent IA | agente de IA | |
| beta | bêta | beta | |
| invite | invitation | invitación | |
| waitlist | liste d’attente | lista de espera | |
| sign in | se connecter | iniciar sesión | |
| sign up, create an account | créer un compte | crear una cuenta | |
| usage policy | politique d’utilisation | política de uso | |
| terms, privacy (Ujeebu's pages) | conditions, confidentialité | términos, privacidad | those pages are in English |
| key (API key) | clé (clé d’API) | clave (clave de API) | |
| Collected on | Collecté le | Recopilado el | followed by the day |

## Left in English on purpose

- The home page's example: its request, its columns, its values, the pages they were read from (and the text read there)
  and its cut reason are a real recorded run. The request set large at the top and the requests of the kinds of lists are
  copy, translated with their marks (`<find>`, `<check>`, `<col>`: what to find, what every row is checked against, a
  column); keep each mark around the same words in the translation.
- An example's title and introduction (written by the admin in English) and every value of its table (as collected).
- Sign in with Ujeebu's own pages, verification, the onboarding and the signed-in app (for now), the API, MCP and the
  agent files.
