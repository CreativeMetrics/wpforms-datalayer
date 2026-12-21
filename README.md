# WPForms DataLayer Integration

Invia ogni invio di WPForms al `dataLayer` di Google Tag Manager con:

- un evento personalizzabile per modulo (default `wpforms_submission`);
- i campi mappati su **chiavi leggibili e stabili** (`lead.email`, `lead.first_name`, `lead.city`, …);
- i dati utente **già normalizzati e hashati** nel formato richiesto da Google (`user_data`) e da Meta (`meta_user_data`);
- un **container GTM esportabile** con variabili, trigger e tag GA4 `generate_lead` pronti.

Funziona con WPForms Lite e Pro, con e senza invio AJAX, con messaggio di conferma o redirect, anche con la cache di pagina attiva.

## Configurazione rapida

1. **WPForms → DataLayer & GTM**: imposta prefisso telefonico, paese e valuta di default.
2. In ogni modulo, nel builder **Impostazioni → DataLayer**:
   - nome evento;
   - modalità dati personali (vedi sotto);
   - campi da escludere;
   - **mappatura campi**: per ogni dato (Email, Telefono, Nome, Cognome, Città, CAP, …) scegli il campo del modulo. Se lasci "Rilevamento automatico" il plugin lo deduce dal tipo e dall'etichetta del campo;
   - **altri campi**: scegli dal menu qualsiasi altro campo del modulo e, se vuoi, il nome della chiave (es. Budget → `lead.budget`). Se lasci vuoto il nome viene ricavato dall'etichetta ("Servizio richiesto" → `lead.servizio_richiesto`). Con "+ Aggiungi campo" puoi aggiungere fino a 20 campi.
3. **WPForms → DataLayer & GTM**: nella tabella dei moduli controlla, per ciascun modulo, quale campo alimenta ogni dato e quali chiavi conterrà il push.
4. **WPForms → DataLayer & GTM → Esporta container**: inserisci l'ID GA4 (e, se vuoi, la conversione Google Ads o il Pixel Meta) e scarica il JSON.
5. In GTM: **Amministrazione → Importa container** → scegli il file → area di lavoro esistente → **Unisci** → *Sovrascrivi gli elementi in conflitto*. Verifica in Anteprima e pubblica.
   Il file è unico per tutto il sito e contiene le variabili di tutti i moduli: se cambi la mappatura di un modulo, riscaricalo e reimportalo. Attenzione: "Sovrascrivi" riporta allo stato originale anche i tag del file che avevi modificato in GTM.

## Payload

```js
{
  event: "wpforms_submission",
  formId: 12,
  formTitle: "Contatti",
  submissionId: "7c6d2ad0-…",     // UUID, utile come transaction/order/event ID per la deduplica
  entryId: 345,                   // solo WPForms Pro
  timestamp: 1797534131,
  value: 1250, currency: "EUR",   // se è presente un campo "Valore del lead" o un totale pagamento

  lead: {                          // chiavi fisse, indipendenti dalle etichette
    company: "ACME Srl", city: "Milano", region: "MI", postal_code: "20100", country: "IT",
    budget: "5000",                // "Altri campi" scelti nel builder
    // email, phone, first_name, last_name, full_name, street, date_of_birth, gender
    // compaiono solo in modalità "In chiaro + hash"
  },

  user_data: {                     // formato Google (GA4 user_data / Enhanced Conversions)
    sha256_email_address: "…", sha256_phone_number: "…",
    address: { sha256_first_name: "…", sha256_last_name: "…", sha256_street: "…",
               city: "milano", region: "mi", postal_code: "20100", country: "IT" }
  },

  meta_user_data: { em, ph, fn, ln, ge, db, ct, st, zp, country },  // Meta, tutti SHA-256

  formFields:     { "Messaggio": "…", "Servizi": ["SEO","Ads"], "Servizi_text": "SEO, Ads" },
  formFieldsById: { field_5: "…", field_6: ["SEO","Ads"] }
}
```

### Modalità dati personali (per modulo)

| Modalità | `lead` / `formFields` | `user_data` | `meta_user_data` |
|---|---|---|---|
| **Solo hash** (default) | senza email, telefono, nome, cognome, via, data di nascita, genere, file | chiavi `sha256_*` | sì |
| In chiaro + hash | tutto | chiavi in chiaro (`email`, `phone_number`, …) | sì |
| Nessun dato personale | come "Solo hash" | — | — |

I campi in "ID campi da escludere" e i campi carta di credito o password non vengono mai inviati, in nessuna forma.

### Normalizzazione

- **Email**: minuscolo e trim. Per Google, sugli indirizzi gmail.com/googlemail.com vengono rimossi i punti prima della `@`.
- **Telefono**: formato E.164 (`+393331234567`) per Google, sole cifre (`393331234567`) per Meta. Ai numeri senza prefisso si aggiunge quello di default; per l'Italia lo zero dei fissi viene mantenuto (`+39 02…`).
- **Nome e cognome**: minuscolo; per Meta anche senza punteggiatura.
- **Città per Meta**: minuscolo, senza accenti e spazi.
- **Data di nascita**: `YYYYMMDD` per Meta. Viene usato il timestamp calcolato da WPForms o il formato data del campo.
- **Importi**: viene usato `amount_raw` di WPForms. Le stringhe come "1.234,56 €" sono gestite.

## Moduli a più pagine (step)

Il push finale `wpforms_submission` contiene i campi di **tutte** le pagine. In più, a ogni step completato (pulsante "Avanti") parte:

```js
{ event: "wpforms_step", formId: 26, formTitle: "Preventivo", stepNumber: 1, stepName: "Contatti", stepTotal: 3 }
```

- Parte una sola volta per step: tornando indietro e poi avanti non si ripete.
- `stepName` è il titolo della pagina impostato nel separatore di pagina (vuoto se non impostato).
- L'ultimo step non ha un evento proprio: si chiude con l'invio (`wpforms_submission`).
- Non contiene dati personali. Si disattiva per singolo modulo nel builder ("Non inviare gli eventi degli step").
- Il container GTM esportato aggiunge il trigger `wpforms_step`, le variabili `dl - stepNumber`, `dl - stepName` e `dl - stepTotal` e il tag **GA4 - Event - form_step**. In GA4 puoi costruire un'esplorazione a imbuto: `form_step` (step 1, 2, …) → `generate_lead`.

## Come viene consegnato il payload

| Invio | Consegna |
|---|---|
| AJAX + messaggio | nella risposta AJAX, pushato all'evento `wpformsAjaxSubmitSuccess` |
| AJAX + redirect interno | token monouso in un cookie: il push avviene **sulla pagina di destinazione** |
| AJAX + redirect esterno | nella risposta AJAX, pushato prima del redirect |
| Non-AJAX (messaggio o redirect) | token monouso in un cookie, letto sulla pagina successiva |

Il token vale 10 minuti e può essere usato una sola volta (transient + `admin-ajax.php?action=wpfdl_pending`). Ogni `submissionId` viene pushato una sola volta, anche dopo un reload. Prima di ogni push le chiavi annidate vengono azzerate, così un secondo invio sulla stessa pagina non eredita i valori del primo.

## Container GTM esportato

- Cartella **WPForms DataLayer**.
- Variabili livello dati `dl - <chiave>` (es. `dl - lead.email`, `dl - formTitle`) **solo per le chiavi che i tuoi moduli inviano davvero**: dipende dai campi presenti, dalla mappatura, dagli altri campi e dalla modalità dati personali.
- Un trigger evento personalizzato per ogni evento configurato nei moduli, chiamato come l'evento (es. `wpforms_submission`).
- Tag **GA4 - Event - generate_lead** con `form_id`, `form_name`, `lead_source`, `value`, `currency`. L'ID di misurazione è scritto nel tag (`G-XXXXXXXXXX` se non indicato).
- (opzionale) **Google Ads - Conversion - generate_lead** con `orderId = submissionId`.
- (opzionale) **Meta Pixel - Event - Lead** (HTML personalizzato, richiede il Pixel base) con `eventID = submissionId` per la deduplica con la CAPI.

**Enhanced Conversions**: crea in GTM una variabile *Dati forniti dall'utente* → *Codice* → `{{dl - user_data}}` e collegala al tag Google o al tag di conversione Ads.

## Per sviluppatori

```php
// Modificare il payload prima del push
add_filter( 'wpforms_datalayer_payload', function ( $payload, $fields, $form_data, $roles ) {
    $payload['lead']['source'] = 'landing-2026';
    return $payload;
}, 10, 4 );
```

```js
// Evento JS dopo ogni push
document.addEventListener('wpformsDataLayerPushed', (e) => console.log(e.detail));
```

## Novità della 3.0.0 (rispetto alla 2.x)

**Correzioni**
- Eliminato il rischio di inviare i dati di un utente a un altro (opzione globale "ultimo invio").
- Hook AJAX corretto (`wpforms_ajax_submit_success_response`); prima il push dipendeva solo da script di riserva.
- Eliminati i push doppi (messaggio di conferma + JS + footer).
- Niente più `session_start()` su ogni pagina, che rompeva la cache, e niente query su `wp_options` a ogni caricamento.
- Corretti l'hash del telefono (E.164), gli importi con la virgola decimale, le date in formato m/d/Y e i nomi con secondo nome.
- Il flag `_debug` non arriva più a GTM.
- Escaping corretto, script vanilla senza jQuery, versione degli asset allineata.
- Pulizia del database alla disinstallazione e migrazione automatica delle vecchie opzioni.
- Se una copia della 2.x è ancora attiva (ad esempio in un'altra cartella), i suoi hook vengono disattivati e un avviso in bacheca chiede di eliminarla.

**Modifiche che possono richiedere un adattamento in GTM**
- Default **"Solo hash"**: email, telefono e nome non sono più in chiaro in `formFields`. Per il comportamento precedente scegli "In chiaro + hash" nel modulo.
- Rimosse le vecchie chiavi derivate in `formFields` (`*_hash`, `*_fb`, `*_domain`, `nome`, `cognome`, …): usa `user_data`, `meta_user_data` e `lead.*`.
- `submissionId` è ora un UUID.
