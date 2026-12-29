> Ticket: oc:9247
> Overview approvata il 2026-12-29 · impronta `65af4e1bf76aa7fa4ce0c82bad4600674d314be9`

# Notes — Azione «Modifica» sui ticket: aggiungere i tag invece di sostituirli

## Modifiche ai requisiti

Nessuna dopo l'approvazione dell'overview.

## Divergenze dal piano, task per task

Nessuna.

## Bug trovati

- **Esc con l'elenco dei tag aperto chiude tutto il modale**, non solo l'elenco: `ChoicePicker` non
  ferma l'evento. È un comportamento di `wm-package`, non corretto qui.

## Decisioni

- **2026-12-29 — L'aggiornamento di `wm-package` esce dal ticket.** Lo decide il dev: lo fa un'altra
  persona, e la PR si mergia dopo. In locale si lavora con il submodule su `develop` (`326e4de7`) e
  le dipendenze installate con `composer update wm/wm-package`; puntatore e `composer.lock` restano
  fuori dai commit. **Scartato:** aggiornare qui il package a `main` (`b80ee2f7`), come previsto
  dalla versione dell'overview nei primi tre commit della PR.
- **2026-12-29 — Tag associati al ticket:** `orchestrator`.

- **2026-12-29 — Il nome dell'asset CSS segue la data di modifica del file** in
  `NovaServiceProvider`, così la cache del browser si aggiorna a ogni modifica. **Scartato:** un nome
  nuovo scritto a mano, da ricordarsi di cambiare ogni volta.
- **2026-12-29 — Tag in ordine alfabetico nell'elenco:** prima non avevano un ordine definito.

## Follow-up

- `wm-package`: Esc in `ChoicePicker` dovrebbe chiudere solo l'elenco.
