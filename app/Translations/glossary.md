# ScourJet glossary: French and Spanish

The words the public pages use, so every page says the same thing the same way. English is the source: the catalogs
(`fr.yml`, `es.yml`) map each English text to its translation. When a word here changes, change it in every entry that
uses it (`php bin/l10n-check.php` lists the entries; the review page `bin/l10n-review.php` shows them side by side).

## Copy rules, every language

- Plain, factual, short. Say what the product does, nothing it does not do, and no list of what it does not do yet: it
  keeps improving (the operator, 2026-11-29). Facts a person needs (a requirement, a price, the legal terms) stay.
- Natural, not word for word: write it the way a good French or Spanish product site would. Keep the meaning, keep it
  short, change the sentence where the language wants it, and prefer the everyday word to the technical one (a "dataset"
  is a table or a list to the reader).
- Sentence case: only the first word of a sentence or heading and names take a capital.
- No em dash, no en dash, no spaced hyphen standing in for one: use a comma, a colon or a full stop.
- No exclamation mark (no `!`, no `¡`).
- Keep every placeholder (`{name}`), every plural argument (`{count, plural, ...}`) and every tag pair (`<signup>...</signup>`)
  of the English text. Plural branches: `one` and `other` (French and Spanish may add `many`, used for millions).
- French: "vous". Spanish: "tú" (customary in apps), neutral Spanish for Spain and Latin America.
- French typography: write a plain space before `:` `;` `?` and inside `« »`; the page turns it into the right no-break space
  (Typography). Apostrophe `’`. "le Web" with a capital W, "e-mail".
- Spanish: `¿...?` around every question, `«...»` for quotes, "la web" in lower case.
- scourjet.com's screens name no Ujeebu, no API and no scraping (the operator, 2026-12-06): a newcomer learns what Ujeebu is from
  the welcome email. Only the footer's "ScourJet is made by Ujeebu", the "by ujeebu" mark beside the logo, the sign-in
  page's "Sign in with Ujeebu" button (a sign-in name like Google's, the operator, 2026-12-06) and the legal pages name it;
  the self-hosted edition's providers are named where they are a choice (the home page's self-hosted part).
- Sign-in buttons say it the way each language's sign-in pages do: "Continuer avec Google", "Continuar con Google"; the
  email one is "Continuer par e-mail", "Continuar con tu correo".

## Names that stay as they are

ScourJet, Ujeebu, ScourJet by Ujeebu (the email sender), ChatGPT, Gemini, Perplexity, Google, Maps, Jobs, News, GitHub,
CSV, XLSX, API, HTTP, MCP, PDF, OpenAlex, arXiv, TED.

## Terms

| English | French | Spanish | Note |
|---|---|---|---|
| search (a ScourJet search) | recherche | búsqueda | |
| run (one execution of a search) | (la recherche, la prochaine fois) | (la búsqueda, la próxima vez) | say it with the search or a time; "exécution" / "ejecución" only where nothing else fits |
| dataset | tableau (what a search returns), liste (what you describe) | tabla, lista | never "jeu de données" / "conjunto de datos": "Recevez-la sous forme de tableau", "Recíbela en una tabla" |
| row | ligne | fila | |
| column | colonne | columna | |
| value | valeur | valor | |
| table | tableau | tabla | |
| entity (what one row is) | élément | elemento | "une ligne par élément"; never "entité" / "entidad" |
| request (what the person writes) | demande | petición | Spanish often says it with the verb: "lo que pides", "lo que pediste" |
| check (a row against the request), checked | vérifier, confronter à votre demande; vérification | verificar; verificación | Spanish "verificar" reads the same everywhere ("comprobar" leans to Spain) |
| verified, matches the page | vérifié, conforme à la page | verificado, coincide con la página | |
| source (the page a value came from) | source | fuente | "Chaque valeur a sa source" |
| reason (why a row was cut) | motif | motivo | "écartée avec son motif", "motif à l’appui" |
| cut (a row set aside, with its reason) | écarter, écartée | descartar, descartada | |
| restore (a cut row) | rétablir | restaurar | |
| keep (a row) | garder (verb), conservée (a kept row) | conservar, conservada | |
| steer (the next run) | orienter (la suite) | guiar | |
| lead (an entry known from a mention) | piste | pista | |
| credits | crédits | créditos | the trial's credits are "crédits offerts" / "créditos gratis" |
| balance | solde | saldo | |
| plan (what a search will read, shown first) | plan | plan | "Validez le plan", "Revisa el plan"; planning: "la préparation du plan" / "preparar el plan" |
| plan (a subscription) | offre | plan | |
| trial | essai | prueba | the button: « Essayer gratuitement » / «Pruébalo gratis» |
| top up | recharger | recargar | |
| Find more (the button) | « En trouver plus » | «Buscar más» | the app's button takes the same words when the app is translated |
| Collected on (an example's day) | Données du | Datos del | followed by the day |
| examples | exemples | ejemplos | |
| AI chat assistant, chat answer | assistant IA; chatbot in a headline | asistente de IA; chatbot in a headline | never "assistant conversationnel" or "chat" alone in French |
| AI agent | agent IA | agente de IA | |
| startup | startup | startup | |
| website | site web | sitio web | French keeps "le Web" with a capital W |
| video | vidéo | video | Spanish without the accent, as most of Latin America writes it |
| beta | bêta | beta | |
| invite | invitation | invitación | |
| waitlist | liste d’attente | lista de espera | |
| sign in | se connecter | iniciar sesión | |
| sign up, create an account | créer un compte | crear una cuenta | |
| usage policy | politique d’utilisation | política de uso | |
| terms, privacy (Ujeebu's pages) | conditions, confidentialité | términos, privacidad | those pages are in English |
| key (API key) | clé (clé d’API) | clave (clave de API) | |
| made by (Ujeebu) | édité par | un producto de | |
| click | cliquer | hacer clic | Spanish: never "pulsar" (it leans to Spain) |

## Left in English on purpose

- The home page's example: its request, its columns, its values, the pages they were read from (and the text read there)
  and its cut reason are a real recorded run. The request set large at the top and the requests of the kinds of lists are
  copy, translated with their marks (`<find>`, `<check>`, `<col>`: what to find, what every row is checked against, a
  column); keep each mark around the same words in the translation.
- An example's title and introduction (written by the admin in English) and every value of its table (as collected).
- The account provider's own sign-in pages, verification, the onboarding and the signed-in app (for now), the API, MCP and
  the agent files.
