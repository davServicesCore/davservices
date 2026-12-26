# Referenzen — Standards, Fundstellen, Hintergrundwissen

Dieser Ordner ordnet die Spezifikationen, auf denen davServices beruht, nach den **drei Protokollen**, die die Bibliothek bedient:

| Teil | Protokoll | Wofür |
|---|---|---|
| **A** | WebDAV | Dateien und Ordner |
| **B** | CalDAV | Kalender, Termine, Aufgaben |
| **C** | CardDAV | Adressbücher und Kontakte |

Davor steht, was für alle drei gilt; danach Gremien und Sichtbarkeit.

---

## Zwei Grundregeln

**Bei Widersprüchen zwischen unseren Anforderungen und einem RFC gewinnt der RFC.** Fällt so ein Widerspruch auf, ist er zu melden — er ist ein Fehler in unserer Spezifikation, nicht im Normtext.

**Die Textfassung eines RFC ist die maßgebliche.** PDF und HTML sind bequemer zu lesen; bei Abweichungen gilt der Text. Das steht in den RFCs selbst so.

## Beigelegte Dateien

| Datei | Inhalt |
|---|---|
| `rfc4918.pdf` | WebDAV-Kern, zum Lesen und Annotieren |
| `rfc4791.pdf` | CalDAV, zum Lesen und Annotieren |
| `download-rfcs.sh` | Holt 31 Spezifikationen als Text nach `rfc/` |
| `download-extensions.sh` | Holt die Herstellerschriften ohne RFC nach `extensions/` |

```bash
./download-rfcs.sh
./download-extensions.sh
```

**Beide Ordner sind in `.gitignore`.** Die Textfassung ist maßgeblich und
jederzeit wieder zu holen; sie mitzuliefern hieße, fremde Dokumente zu
verteilen.

---

# Gemeinsame Grundlagen

Diese gelten für alle drei Protokolle und werden in den Teilen A bis C nicht wiederholt.

## Das Fundament: HTTP

WebDAV ist keine eigenständige Sprache, sondern eine Erweiterung von HTTP. Alles, was HTTP über Statuscodes, konditionale Anfragen, ETags, `Range` und Verbindungsbehandlung sagt, gilt unverändert.

| RFC | Inhalt | Wofür man es braucht |
|---|---|---|
| [9110](https://www.rfc-editor.org/rfc/rfc9110.txt) | HTTP Semantics | Statuscodes, Methoden, konditionale Anfragen — §13.2.2 enthält die Auswertungsreihenfolge von `If-Match` und Verwandten |
| [9111](https://www.rfc-editor.org/rfc/rfc9111.txt) | HTTP Caching | Nur am Rande: DAV-Antworten sind meist nicht cachefähig |
| [9112](https://www.rfc-editor.org/rfc/rfc9112.txt) | HTTP/1.1 | Nachrichtenaufbau, `Transfer-Encoding`, `Expect: 100-continue` |
| [7617](https://www.rfc-editor.org/rfc/rfc7617.txt) | HTTP Basic Authentication | Das Verfahren, das praktisch alle DAV-Clients verwenden |

**Wichtig:** RFC 4918 und RFC 4791 verweisen noch auf RFC 2616, den abgelösten HTTP/1.1-Text. Bei Zweifelsfragen zur HTTP-Semantik gilt RFC 9110.

## Zugriffskontrolle

Alle drei Protokolle setzen dasselbe Rechtemodell voraus.

| RFC | Inhalt |
|---|---|
| [3744](https://www.rfc-editor.org/rfc/rfc3744.txt) | WebDAV Access Control Protocol |
| [5397](https://www.rfc-editor.org/rfc/rfc5397.txt) | Current Principal Extension — welcher Principal zum angemeldeten Benutzer gehört |

| Frage | Fundstelle |
|---|---|
| Welche Privilegien gibt es, wie aggregieren sie? | RFC 3744 §3 |
| Wie ist `DAV:acl` aufgebaut? | RFC 3744 §5.5 |
| Was ist ein Principal, was eine Principal-Kollektion? | RFC 3744 §4, §5.8 |
| Wie funktioniert `principal-property-search`? | RFC 3744 §9.4 |
| Welches Privileg braucht welche Methode? | RFC 3744 Anhang B |
| Wer bin ich, und was steht da, wenn niemand angemeldet ist? | RFC 5397 §3 |
| Welche dieser Eigenschaften ist nicht geschützt? | RFC 3744 §4.3 — und sonst keine |
| Wann gehört `DAV:cannot-modify-protected-property` in die Antwort? | RFC 4918 §9.2.1 und §16, RFC 3253 §3.12 |

**Geschützt heißt: gar nicht schreibbar.** RFC 3744 §4.1, §4.2 und §4.4 öffnen
jeweils mit „This protected property", RFC 5397 §3 sagt „Protected: This
property is computed on a per-request basis, and therefore is protected" — und
RFC 4918 §15 sagt, was das für einen `PROPPATCH` bedeutet: „A protected
property is one that cannot be changed with a PROPPATCH request." Die einzige
Eigenschaft aus §4 ohne diesen Satz ist `DAV:group-member-set` (§4.3) — was
nicht heißt, daß dieser Server sie schreiben ließe: wer in einer Gruppe ist,
ist Sache der Anwendung, und die Abweisung ist dann die andere von §9.2.1s
zwei `403`, „The client, for reasons the server chooses not to specify,
cannot alter one of the properties". Seit dem 24.12.2026 weist
`Plugin\Principals` auch `DAV:current-user-principal` ab; vorher wurde der
Schreibversuch mit `200` bestätigt, auf dem Knoten abgelegt und beim nächsten
Lesen vom berechneten Wert verdeckt.

**Und wo der Schutz steht, steht jetzt auch, warum.** Bis zum 24.12.2026
antwortete ein `PROPPATCH` auf §4.1, §4.2 oder §4.4 einen nackten `403` ohne
`DAV:error`. RFC 4918 §9.2.1 verlangt dafür als SOLL die Vorbedingung
`DAV:cannot-modify-protected-property`, und wofür genau, sagt RFC 3253 §3.12,
auf das §16 verweist: für „a property that is defined by this document, as
being protected for that kind of resource". **Die Art der Ressource
entscheidet also**, und wie ein Prinzipal seine nennt, sagt RFC 3744 §4: „a
principal MUST report the DAV:principal XML element in the value of the
DAV:resourcetype property". `Dav\Property\ProtectedProperties` fragt den
Knoten danach und nimmt dazu, was ein Memo für diese Art schützt — ein
eigener Prinzipal-Knoten einer Anwendung ist damit mitgemeint.

**Was man wissen muss:** Privilegien sind hierarchisch. `DAV:all` enthält `DAV:read` und `DAV:write`; `DAV:write` enthält `write-content`, `write-properties`, `bind` und `unbind`. Eine Implementierung, die diese Aggregation nicht korrekt auflöst, gewährt entweder zu viel oder zu wenig — beides fällt erst spät auf.

## Synchronisation

| RFC | Inhalt |
|---|---|
| [6578](https://www.rfc-editor.org/rfc/rfc6578.txt) | Collection Synchronization for WebDAV |

| Frage | Fundstelle |
|---|---|
| Wie funktioniert `sync-collection`? | §3 |
| Wann liefere ich `DAV:valid-sync-token`? | §3.2 |
| Wie kürze ich eine zu große Antwort? | §3.6, und §5.17 von RFC 5323 für `DAV:limit` |
| Woher kommt `CS:getctag`? | aus keinem RFC — siehe unten |

**Was man wissen muss:** Der Sync-Token ist für den Client undurchsichtig — er darf beliebig aufgebaut sein, muss aber je Kollektion eindeutig und monoton sein. Ein Client mit zu altem Token muss `403` mit `DAV:valid-sync-token` erhalten; dann führt er einen Vollabgleich durch. Antwortet man stattdessen mit einer leeren Liste, hält er die Kollektion für unverändert und bemerkt Löschungen nie.

### `CS:getctag` hat keinen RFC

**Die maßgebliche Schrift ist eine Herstellerschrift**, und das ist nachgesehen, nicht angenommen: `caldav-ctag-03`, „Calendar Collection Entity Tag (CTag) in CalDAV", C. Daboo, Apple, 27.05.2015 — eine Calendar-Server-Erweiterung, die nie ein IETF-Dokument wurde. `download-extensions.sh` holt sie nach `extensions/`.

**Sie hebt sich selbst auf**, und zwar in ihrer eigenen Kurzfassung: „The feature defined by this specification is now deprecated in favor of support for the WebDAV Sync REPORT as defined by [RFC6578]." Im gleichen Absatz steht aber auch, wie ein Server sie trotzdem tragen darf — „by simply using the DAV:sync-token property value for the getctag property value, in order to provide backwards compatibility with old clients" —, und genau so tut davServices es. R-SYNC-06 verlangt die Eigenschaft „zusätzlich", nicht anders.

**Ein Satz zeigt in die Gegenrichtung von RFC 6578 §4**: §4.1 der Erweiterung hat `getctag` „SHOULD be returned by a PROPFIND DAV:allprop request", RFC 6578 §4 hat `DAV:sync-token` „SHOULD NOT". Zwei SOLL-Sätze über dieselbe Zahl, jeder für die Eigenschaft befolgt, über die er geschrieben ist.

## Diensterkennung

| RFC | Inhalt |
|---|---|
| [6764](https://www.rfc-editor.org/rfc/rfc6764.txt) | Locating Services for Calendaring and Contacts |
| [8615](https://www.rfc-editor.org/rfc/rfc8615.txt) | Well-Known Uniform Resource Identifiers |

| Frage | Fundstelle |
|---|---|
| Wie findet ein Client den Server aus einer E-Mail-Adresse? | RFC 6764 §6 (DNS SRV und TXT) |
| Was liegt unter `/.well-known/caldav`? | RFC 6764 §5 |

**Was man wissen muss:** Ohne `.well-known` muss jeder Nutzer den vollständigen DAV-Pfad von Hand eintippen. Das ist die häufigste Hürde bei selbst gehosteten Servern. Die Weiterleitung dorthin ist die **einzige** Stelle im Projekt, an der eine externe Umleitung zulässig ist — überall sonst schadet sie DAV-Clients.

Seit dem 24.12.2026 beantwortet `Plugin\Discovery` die beiden URIs aus §9.1 mit einem `307` auf den Kontextpfad, den die Anwendung dem Server übergeben hat. Die DNS-Hälfte der Diensterkennung — SRV- und TXT-Einträge aus §3 und §4 — bleibt Sache des Betriebs; §7 sagt das selbst.

**Von §7 trägt der Server genau einen Punkt**, die übrigen drei sind Betriebssache (Anmeldenamen, TLS-Zertifikat, DNS-Einträge). Dieser eine: „Servers MUST force authentication for "PROPFIND" requests that retrieve the DAV:current-user-principal property". Seit dem 24.12.2026 weist `Plugin\Principals` ein solches `PROPFIND` ab, sobald eine Anwendung den Schalter `authenticationIsForced` setzt — abgeschaltet bleibt er, weil RFC 5397 §3 für jeden Server ohne §7-Pflicht das Gegenteil verlangt.

## Kollationen

| RFC | Inhalt |
|---|---|
| [4790](https://www.rfc-editor.org/rfc/rfc4790.txt) | Internet Application Protocol Collation Registry |
| [5051](https://www.rfc-editor.org/rfc/rfc5051.txt) | `i;unicode-casemap` |

**Was man wissen muss:** CalDAV und CardDAV schreiben vor, dass Textvergleiche nach einer benannten Kollation erfolgen. Pflicht sind `i;octet` (bytegenau) und `i;ascii-casemap` (Großschreibung nur für A–Z ignoriert). `i;unicode-casemap` ist optional, wird aber von Clients erwartet, sobald Umlaute im Spiel sind. Alle Vergleiche sind **Teilzeichenketten**-Vergleiche, keine Gleichheitsprüfungen.

## Kontingente und erweitertes MKCOL

| RFC | Inhalt | Anmerkung |
|---|---|---|
| [4331](https://www.rfc-editor.org/rfc/rfc4331.txt) | Quota and Size Properties | `quota-available-bytes`, `quota-used-bytes` |
| [5689](https://www.rfc-editor.org/rfc/rfc5689.txt) | Extended MKCOL | Nötig, um Adressbücher anzulegen — CardDAV hat kein eigenes `MKADDRESSBOOK` |

---

# Teil A — WebDAV: Dateien und Ordner

## Was es ist

WebDAV erweitert HTTP um das, was zum Bearbeiten von Dateien über das Netz fehlt: Eigenschaften an Ressourcen, Verzeichnisse als eigenständiges Konzept, Kopieren und Verschieben, sowie Sperren gegen gleichzeitiges Überschreiben.

In davServices ist WebDAV **das Fundament** — CalDAV und CardDAV sind Aufsätze darauf. Wer den Kern nicht korrekt umsetzt, bekommt die beiden anderen nicht zum Laufen.

## Normative Grundlage

| RFC | Inhalt | Verbindlichkeit |
|---|---|---|
| [4918](https://www.rfc-editor.org/rfc/rfc4918.txt) | HTTP Extensions for WebDAV — löst RFC 2518 ab | **MUSS vollständig** |
| [2518](https://www.rfc-editor.org/rfc/rfc2518.txt) | WebDAV, von RFC 4918 abgelöst | **nur** §14 und Anhang 3, auf die RFC 4791 §1.2 für die XML-Verarbeitung namentlich verweist; der Text selbst gilt sonst nicht mehr |
| [3744](https://www.rfc-editor.org/rfc/rfc3744.txt) | Access Control | MUSS |
| [4331](https://www.rfc-editor.org/rfc/rfc4331.txt) | Quota | MUSS |
| [5689](https://www.rfc-editor.org/rfc/rfc5689.txt) | Extended MKCOL | MUSS |
| [6578](https://www.rfc-editor.org/rfc/rfc6578.txt) | Collection Synchronization | MUSS |
| [3253](https://www.rfc-editor.org/rfc/rfc3253.txt) | Versioning (DeltaV) | **nur** §3.6, die Definition von `REPORT`, und §3.12, auf das RFC 4918 §16 für `DAV:cannot-modify-protected-property` verweist |
| [5842](https://www.rfc-editor.org/rfc/rfc5842.txt) | BIND — mehrere URLs auf dieselbe Ressource | nicht umgesetzt, zur Kenntnis |
| [5323](https://www.rfc-editor.org/rfc/rfc5323.txt) | SEARCH (DASL) | **nur** §5.17 (`DAV:limit`, das RFC 6578 §3.7 übernimmt) und §2.3.1/§2.3.4 (die Gestalt des `507`); die Methode `SEARCH` selbst nicht umgesetzt |

## Was man wissen muss

**Das Ressourcenmodell.** Es gibt Kollektionen und Nicht-Kollektionen. Eine Kollektion ist kein Verzeichnis im Dateisystemsinn, sondern eine Ressource mit `DAV:collection` im `resourcetype`. Der Unterschied wird bei `DELETE` und `MOVE` mit `Depth` relevant.

**Lebende und tote Properties.** Lebende berechnet der Server (`getcontentlength`, `getetag`, `resourcetype`); tote speichert er nur ab, ohne den Inhalt zu deuten. Eine tote Property kann beliebiges XML enthalten und muss verlustfrei zurückgegeben werden — auch verschachtelte Elemente mit fremden Namensräumen.

**»Verlustfrei« ist eine Liste, keine Haltung.** §4.3 zählt auf, was erhalten bleiben muß, und zwar in den Begriffen des XML Information Set: Namensraum, lokaler Name, die Attribute und »[children] of type element or character«. Das letzte Stück ist das, was man übersieht: Kinder sind im Infoset **eine** geordnete Liste, in der Text und Elemente nebeneinander stehen. Die Empfehlung sagt es in §2.2 selbst — zu `[children]` eines Elements »An ordered list of child information items, in document order«, und diese Liste »contains element, processing instruction, unexpanded entity reference, character, and comment information items«, während im selben Abschnitt zu `[attributes]` steht: »An unordered set of attribute information items«. Geordnete Liste gegen ungeordnete Menge, auf einer Seite und aus einer Feder; wer §4.3s Aufzählung für vier gleichrangige Felder hält, hat genau diesen Unterschied überlesen. Und die Grenzen eines CDATA-Abschnitts stehen im Anhang derselben Empfehlung unter dem, was **nicht** im Information Set ist, während §2.6 für jedes Datenzeichen einen Zeichenknoten vorsieht, »whether literally, as a character reference, or within a CDATA section« — ein Server muß also die Zeichen zurückgeben und darf die Klammern vergessen. Wer Text als ein Feld neben den Kindern hält, bekommt aus §4.3.1s eigenem `x:notes` — »Jane has been working way `<h:em>`too`</h:em>` long on the long-awaited revision of …« — die Antwort »Jane has been working way  long on the long-awaited revision of …`<h:em>`too`</h:em>`«: jedes Stück da, der Satz hin. Genau diese Gestalt zeigt §4.3.1 als Beispiel, und §14.17 schickt den Eigentümer eines Locks durch dieselbe Vorschrift. Seit dem 25.12.2026 hält `Xml\Element` die eine Liste, die das Infoset hat.

**Und der Präfix ist ein SOLL, kein KANN.** Dieselbe Aufzählung endet mit einem Satz, den man überliest: »Since prefixes are used in some XML vocabularies (XPath and XML Schema, for example), servers SHOULD preserve, for any Information Item in the value« den »[prefix]«. Eine Bibliothek, die Namen als `{namespace}localname` führt — und das ist hier Absicht, weil ein Präfix für die Auswertung nichts bedeutet —, verliert den Präfix sonst an der Tür. Das ist kein Widerspruch zu R-XML-03, sondern eine zweite Pflicht daneben: auswerten nach Namensraum, zurückgeben unter dem Präfix, unter dem es ankam. Seit dem 25.12.2026 trägt `Xml\Element` die Schreibweise deshalb **neben** dem Namen: `prefixes()` nennt sie, und nur `Xml\Writer` liest sie. Wo dieses SOLL auf §8.2s MUSS trifft, entscheidet das MUSS — ein Präfix, den die Installation vergeben hat, ein Präfix, den ein anderer Namensraum des Dokuments schon trägt, und die beiden reservierten sind nicht zu haben. Was das Infoset einem Namen ohne Präfix zuschreibt, ist übrigens kein leerer Präfix, sondern gar keiner: »If the name is unprefixed, this property has no value« — und »no value« ist dort ausdrücklich ein eigener Wert, von allen anderen verschieden. Einem Standard-Namensraum einen Präfix zu geben erhält ihn also nicht — und seit dem 25.12.2026 bekommt er auch keinen. Ein Dokument hält zu einer Zeit genau einen Standard-Namensraum, und dieser Schreiber deklariert an der Wurzel: also wird genau ein Namensraum eines Dokuments ohne Präfix geschrieben, der erste, der danach fragt. **Drei fragen nie.** Einer, in dem ein Attribut steht — »The namespace name for an unprefixed attribute name always has no value« (»Namespaces in XML 1.0« §6.2), ein Attribut kommt also nur über einen Präfix in einen Namensraum, und ihn bar zu schreiben nähme es aus jedem heraus; §8.2s MUSS geht diesem SOLL vor. Ein Dokument, in dem ein Element in gar keinem Namensraum steht, hat keinen zu vergeben — die Vorgabedeklaration gilt für jeden unpräfigierten Elementnamen darunter, und §4.3 hält »[namespace name]« mit einem MUSS, »[prefix]« nur mit einem SOLL, also weicht der Präfix. Und was die Installation benannt hat, ist ohnehin nicht zu haben. Zwei Sätze weiter steht zudem ein MUSS, das man nur durch Wegsehen erfüllt: »Servers MUST ignore the XML attribute xml:space if present and never use it to change whitespace handling.«

**Der Präfix `xml` gehört niemandem.** §8.2 verlangt von allem, was dieser Server sendet, es müsse »well formed and use namespaces correctly« sein. Was daran richtig ist, steht in »Namespaces in XML 1.0« §3 unter »Reserved Prefixes and Namespace Names«: `xml` ist an `http://www.w3.org/XML/1998/namespace` gebunden, darf deklariert werden oder nicht — und »Other prefixes MUST NOT be bound to this namespace name«. Ein Schreiber, der sich Präfixe aus dem Namensraum selbst ausrechnet, muß diese beiden ausnehmen — und keinen von ihnen erklären: der erste braucht es nicht, der zweite darf es nicht.

**`207 Multi-Status`.** Die zentrale Antwortform. Sie enthält je Ressource einen eigenen Statuscode; die Gesamtantwort ist immer `207`, selbst wenn alle Teilantworten Fehler sind. Ein Client, der nur den äußeren Status auswertet, bekommt falsche Ergebnisse — deshalb muss die Struktur exakt stimmen.

**Die Compliance-Klassen.** Der `DAV`-Header nennt sie: `1` für den Kern, `2` für Locking, `3` für RFC 4918 statt 2518. Dazu benannte Fähigkeiten wie `access-control`, `extended-mkcol`, `calendar-access`, `addressbook`. Clients entscheiden anhand dieses Headers, was sie überhaupt versuchen.

**Der `If`-Header ist die schwierigste Einzelstelle des Protokolls.** Er kombiniert Lock-Tokens und ETags zu getaggten und ungetaggten Listen mit optionalem `Not`; die Auswertung ist eine Konjunktion von Disjunktionen. Er wird selten von Hand getestet, weil ihn nur wenige Clients erzeugen — bis einer es tut.

**Preconditions sind XML, nicht nur Statuscodes.** Schlägt eine Vorbedingung fehl, genügt kein blanker `403`. Die Antwort muss ein `DAV:error`-Element mit dem passenden Kindelement enthalten, damit der Client weiß, was schiefging.

## Frage → Fundstelle

| Frage | Fundstelle in RFC 4918 |
|---|---|
| Wie muss `PROPFIND` antworten? | §9.1 |
| Welche Statuscodes gehören in `propstat`? | §9.1.2 |
| Was bedeutet `Depth` je Methode? | §9.1 (PROPFIND), §9.6 (DELETE), §9.8/§9.9 (COPY/MOVE), §9.10 (LOCK) |
| **Wie ist der `If`-Header aufgebaut und auszuwerten?** | **§10.4** |
| Wie funktionieren `LOCK` und `UNLOCK`? | §6, §9.10, §9.11 |
| Was ist ein Lock-Token, wie lange gilt es? | §6.5, §10.7 (`Timeout`) |
| Wann liefere ich `207`? | §13 |
| Welche Statuscodes definiert WebDAV neu? | §11 (`207`, `422`, `423`, `424`, `507`) |
| Wie verhalten sich `COPY` und `MOVE` bei `Overwrite`? | §9.8, §9.9 |
| Welche Live-Properties sind Pflicht? | §15 |
| Wie muss `PROPPATCH` sich verhalten, wenn eine Property scheitert? | §9.2 — atomar, `424` für die übrigen |
| **Was heißt »verlustfrei« bei einer toten Property genau?** | **§4.3 — die Liste der Information Items; §4.3.1 zeigt sie an gemischtem Inhalt** |
| Darf der Server den Eigentümer eines Locks anfassen? | §14.17 — nur wenn der Client nichts geschickt hat; was dort stehen darf, sagt dessen Extensibility-Zeile |
| Welchen Präfix darf `http://www.w3.org/XML/1998/namespace` tragen? | §8.2 verlangt »use namespaces correctly«; die Regel selbst steht in »Namespaces in XML 1.0« §3 |
| **Darf ein Kind anders stehen, als das Fragment es schreibt?** | **§17 — „irrelevant unless otherwise stated"; wie eine solche Feststellung aussieht, zeigt §9.2** |
| Wie ist XML zu verarbeiten, was ist verboten? | §17, §20.6 (Entity-Angriffe) |
| Was tut ein Leser mit einem Element, das er nicht kennt? | §17 und Anhang A.4 — und dasselbe als Ablauf in RFC 2518 Anhang 3, auf den RFC 4791 §1.2 verweist |
| Welche Sicherheitsfragen stellt WebDAV? | §20 |

## Links

| Link | Was dort steht |
|---|---|
| [rfc-editor.org/rfc/rfc4918.txt](https://www.rfc-editor.org/rfc/rfc4918.txt) | Maßgebliche Textfassung |
| [datatracker.ietf.org/doc/html/rfc4918](https://datatracker.ietf.org/doc/html/rfc4918) | HTML mit Querverweisen, Errata-Anzeige und Liste aktualisierender Dokumente. Für die tägliche Arbeit angenehmer als der Text. |
| [webdav.org/specs/rfc4918.pdf](http://www.webdav.org/specs/rfc4918.pdf) | PDF zum Drucken und Annotieren |
| [webdav.org/specs/](http://www.webdav.org/specs/) | Die gesamte WebDAV-Spezifikationsfamilie auf einer Seite, jeweils als Text, PDF und XML. Nützlich, wenn man die RFC-Nummer nicht kennt. |
| [webdav.org/other/faq.html](http://www.webdav.org/other/faq.html) | Die WebDAV-FAQ. Beste erste Anlaufstelle für alle im Team, die noch nicht mit DAV gearbeitet haben: was WebDAV ist, wie es sich zu HTTP verhält, was die Klassen bedeuten. |
| [webdav.org](http://www.webdav.org/) | Die historische Sammelstelle rund um WebDAV. Inhaltlich weitgehend auf dem Stand der frühen 2000er; Spezifikationsseite, FAQ und Werkzeuge sind weiterhin nützlich. |

## Werkzeuge

| Werkzeug | Zweck |
|---|---|
| [Litmus](http://www.webdav.org/neon/litmus/) | Referenz-Testsuite für WebDAV. Die Klassen `basic`, `copymove`, `props` und `locks` sind Abnahmekriterium. |
| [cadaver](http://www.webdav.org/cadaver/) | Kommandozeilen-DAV-Client. Um von Hand nachzusehen, was der Server tatsächlich antwortet. |
| `curl -X PROPFIND` | Für schnelle Einzelprüfungen völlig ausreichend. |

## Typische Stolpersteine

| Symptom | Ursache |
|---|---|
| Synchronisation scheitert bei manchen Dateien | Apaches `MultiViews` verändert bei Dateien ohne Endung die aufgelöste Ressource |
| Niemand kann sich anmelden, kein Fehler im Log | Der `Authorization`-Header erreicht PHP unter FastCGI nicht |
| `PROPFIND` kommt nie an | Ein natives `mod_dav` fängt die Anfrage vor PHP ab |
| Clients verlieren Daten | Eine externe Umleitung im Front Controller; DAV-Clients folgen ihr bei `PROPFIND`, `PUT` und `MOVE` unzuverlässig |
| Clients löschen lokal alles | Der Server antwortet mit `404` statt `503`, etwa im Wartungsmodus |

---

# Teil B — CalDAV: Kalender, Termine, Aufgaben

## Was es ist

CalDAV modelliert einen Kalender als WebDAV-Kollektion, deren Kindressourcen jeweils ein iCalendar-Objekt enthalten. Dazu kommen Suchabfragen über `REPORT`, eine eigene Berechtigung für Belegtzeiten und mehrere Kollektions-Properties für Grenzwerte.

CalDAV ist der **umfangreichste Teil** des Vorhabens — nicht wegen des Protokolls, sondern wegen des Datenformats darunter.

## Normative Grundlage

| RFC | Inhalt | Verbindlichkeit |
|---|---|---|
| [4791](https://www.rfc-editor.org/rfc/rfc4791.txt) | CalDAV | **MUSS vollständig** |
| [5545](https://www.rfc-editor.org/rfc/rfc5545.txt) | iCalendar — löst RFC 2445 ab | **MUSS vollständig** |
| [5546](https://www.rfc-editor.org/rfc/rfc5546.txt) | iTIP — Einladungsabläufe | MUSS |
| [6638](https://www.rfc-editor.org/rfc/rfc6638.txt) | CalDAV Scheduling | MUSS |
| [7986](https://www.rfc-editor.org/rfc/rfc7986.txt) | Neue iCalendar-Properties (`COLOR`, `IMAGE`, `CONFERENCE`, `NAME`) | SOLL |
| [6047](https://www.rfc-editor.org/rfc/rfc6047.txt) | iMIP — iTIP über E-Mail | v1.1 |
| [7529](https://www.rfc-editor.org/rfc/rfc7529.txt) | Nicht-gregorianische Wiederholungen | KANN |
| [7953](https://www.rfc-editor.org/rfc/rfc7953.txt) | `VAVAILABILITY` | KANN |
| [8607](https://www.rfc-editor.org/rfc/rfc8607.txt) | Managed Attachments | KANN |

## Was man wissen muss

**Ein Objekt, eine UID, ein Komponententyp.** Eine Kalenderressource darf nur Komponenten **eines** Typs enthalten (plus `VTIMEZONE`), nur **eine** `UID`, und keine `METHOD`-Eigenschaft. Die `UID` muss innerhalb der Kollektion eindeutig sein. (RFC 4791 §4.1)

**Die gesamte Wiederholungsreihe liegt in einer Ressource.** Auf die Hauptkomponente folgen die überschriebenen Instanzen mit `RECURRENCE-ID` — alle in derselben Datei. Das vermeidet die Frage, wie viele Instanzen man speichert, verlagert die Arbeit aber vollständig auf den Server: Er muss die Reihe entfalten, um Zeitraumfragen zu beantworten. (§3.2, §4.1)

**Die Zeitraumfilterung ist der Kern.** RFC 4791 §9.9 enthält Tabellen je Komponententyp, die festlegen, wann eine Komponente einen Zeitraum überlappt. Bei `VTODO` sind es **acht Fallunterscheidungen**, abhängig davon, welche der Eigenschaften `DTSTART`, `DURATION`, `DUE`, `COMPLETED` und `CREATED` vorhanden sind. Bei `VEVENT` hängt es davon ab, ob `DTEND` oder `DURATION` gesetzt ist und ob `DTSTART` ein Datum oder ein Zeitpunkt ist — fehlt beides, gilt ein Tag bei Datum und null Sekunden bei Zeitpunkt.

Diese Tabellen lassen sich aus keiner Zusammenfassung rekonstruieren. Sie sind vor der Umsetzung vollständig zu lesen.

**Floating Time.** iCalendar kennt Datums- und Zeitangaben ohne Zeitzone. Sie bedeuten „dieselbe Uhrzeit, egal wo" und müssen für Zeitraumvergleiche erst aufgelöst werden — gegen `CALDAV:timezone` aus der Anfrage, ersatzweise gegen `CALDAV:calendar-timezone` der Kollektion. (§7.3)

**Starke ETags sind Pflicht — mit einer Ausnahme, die alles bestimmt.** RFC 4791 §5.3.4 verlangt einen starken ETag auf jeder Kalenderressource. Speichert der Server aber etwas anderes, als der Client gesendet hat, **darf er keinen starken ETag zurückgeben**. Genau daraus folgt unsere Regel, bei serverseitiger Änderung gar keinen ETag zu senden: Der Client muss dann neu abrufen, statt mit einer veralteten lokalen Fassung weiterzuarbeiten.

**`read-free-busy` ist eine eigene Berechtigung.** Sie ist in `DAV:read` enthalten, muss aber auch **ohne** `DAV:read` vergeben werden können. Wer sie hat, darf `free-busy-query` stellen, aber weder `GET` noch `PROPFIND` — er sieht Belegtzeiten ohne Details. (§6.1.1)

**Grenzwerte sind Properties.** `max-resource-size`, `min-date-time`, `max-date-time`, `max-instances`, `max-attendees-per-instance`. Sie sind laut RFC optional, aber ohne sie kann ein Client eine Wiederholungsregel hochladen, die Milliarden Instanzen erzeugt. RFC 4791 §11 nennt genau das als Denial-of-Service-Beispiel.

## Frage → Fundstelle

| Frage | Fundstelle in RFC 4791 |
|---|---|
| Was darf in einer Kalender-Kollektion liegen? | §4.1, §4.2 |
| Warum nur ein Komponententyp je Ressource? | §4.1 |
| Wie wird `MKCALENDAR` beantwortet? | §5.3.1, Statuscodes §5.3.1.1 |
| Welche Preconditions gelten bei `PUT`, `COPY`, `MOVE`? | §5.3.2.1 |
| Wie behandle ich `X-`-Eigenschaften? | §5.3.3 |
| Warum starke ETags, und wann keine? | §5.3.4 |
| Wie funktioniert `read-free-busy`? | §6.1.1 |
| Wo liegt `calendar-home-set`? | §6.2.1 |
| Wie ist `calendar-query` aufgebaut? | §7.8, XML in §9.5 und §9.7 |
| Wie funktioniert `calendar-multiget`? | §7.9 |
| Wie erzeuge ich `free-busy-query`? | §7.10 — enthält die Zuordnung von `TRANSP` und `STATUS` auf `FBTYPE` |
| **Gilt RFC 4918 §17 für diese Fragmente?** | **§1.2 — verwiesen wird auf RFC 2518 §14 und Anhang 3; die Reihenfolge gibt keiner von beiden frei** |
| **Wie prüfe ich `time-range` genau?** | **§9.9** |
| Was macht `expand` gegenüber `limit-recurrence-set`? | §9.6.5 gegen §9.6.6 |
| Wie schränke ich `calendar-data` ein? | §9.6 und §9.6.1 bis §9.6.4 |
| Welche Kollationen sind Pflicht? | §7.5, Property in §7.5.1 |
| Wie behandle ich Floating Time? | §7.3 |
| Welche Grenzwert-Properties gibt es? | §5.2.5 bis §5.2.9 |
| Wie sollen Clients synchronisieren? | §8.2 — Empfehlungen, keine Pflicht, aber aufschlussreich für das Serververhalten |
| Was tut ein Filterleser mit einem fremden Element? | §1.2 verweist dafür auf RFC 2518 §14 und Anhang 3; derselbe MUSS steht heute in RFC 4918 §17 |
| Welche Sicherheitsfragen stellt CalDAV? | §11 |

**Erst streichen, dann urteilen.** RFC 4791 §1.2 bindet jede XML-Verarbeitung
dieser Bibliothek an RFC 2518 Anhang 3, und der schreibt den Ablauf an einem
`DAV:propfind` aus, das nur ein unbekanntes Element trägt: „As the server does
not understand the expired-props element … it must ignore it. Thus the server
sees an empty propfind, which by the definition of the propfind element is
illegal." Ein Element, das die Produktion nicht kennt, ist also **nicht da** —
auch eines, das in einer anderen Produktion desselben Memos vorkommt, denn RFC
4918 §17 zählt ausdrücklich „one that may be used in another context but is
not expected here" dazu. Abgewiesen wird danach der Rest, nie der Fremdling:
bleibt eine unerlaubte Kombination von Namen stehen, die die Produktion kennt,
bleibt es beim `400` — „There is no kindness in accepting illegal combinations
of XML elements." Seit dem 24.12.2026 arbeiten die sechs Leser von §9.6,
§9.6.1, §9.7, §9.7.1, §9.7.2 und §9.7.3 in dieser Reihenfolge, und seit dem
25.12.2026 ebenso die vier CardDAV-Gegenstücke zu RFC 6352 §10.4, §10.5,
§10.5.1 und §10.5.2 — dort steht die Erlaubnis im Memo selbst, ohne Verweis:
„Extension elements (elements not already defined as valid child elements) may
be added anywhere, except when explicitly stated otherwise." Und seit dem
25.12.2026 auch die `ACL`-Methode selbst, die RFC 3744 §10 die Regel mit
Abschnittsnummer abverlangt.

**Nicht überall wird gestrichen, und RFC 4918 §17 sagt wo nicht.** Der Abschnitt
unterscheidet die Inhaltsmodelle: „For element type definitions of "ANY", the
normative text definition for that element defines what can be in it and what
that means" — gegenüber „For other element type definitions, including "EMPTY",
extension elements MAY be added". In einem `DAV:privilege` (`ANY`) ist deshalb
nichts unerwartet: jedes Element dort ist der Name eines Rechts, und ein
unbekannter Name wird als unbekanntes Recht beantwortet, nicht weggestrichen.
Was nach dem Streichen übrig ist, beurteilt weiterhin das Fragment — „With DTD
validation relaxed by the rules above, the constraints described by the DTD
fragments are normative."

**Und die Reihenfolge gibt nicht jedes Memo frei.** Dieselbe Aufzählung trägt
den Satz „Element ordering is irrelevant unless otherwise stated", und der Satz
davor sagt, um wessen Fragmente es geht: „XML DTD fragments are included for
all the XML elements defined in this specification." Wie eine solche
Feststellung aussieht, zeigt dasselbe Memo in §9.2: „Servers MUST process
PROPPATCH instructions in document order (an exception to the normal rule that
ordering is irrelevant)." Eine Folge, die ein Fragment schreibt, ist diese
Feststellung **nicht** — sonst beschriebe der Satz nichts, denn ungültig gegen
eine DTD kann richtiges XML der Reihenfolge wegen nur dort werden, wo die DTD
eine Folge schreibt. Darum werden `DAV:propfind` und `DAV:lockinfo` hier nach
Namen gelesen, in jeder Reihenfolge.

RFC 4791 steht außerhalb davon: §1.2 bindet die Verarbeitung seines XML an
„the rules described in [RFC2518]; in particular, Section 14, and Appendix 3 of
that specification", und den Entwurf, aus dem RFC 4918 wurde, führt es allein
unter den informativen Verweisen (§14.2). RFC 2518 gibt keine Reihenfolge frei:
§14 ist die Ignorierregel, und die einzige Stelle, die Reihenfolge nennt, steht
in dem Absatz, der mit „There is no kindness in accepting illegal combinations
of XML elements" endet. Deshalb halten `CompFilter`, `PropFilter`,
`CalendarData` und `CalendarDataFilter` die Folge, die ihr Fragment schreibt —
so wie jedes Beispiel dieses Memos sie sendet. Die jüngeren Memos derselben
Familie sagen den Satz jeweils selbst (RFC 6352 §2, RFC 6578 §2, RFC 5689 §2),
was keines von ihnen nötig hätte, reiste er mit einem Verweis mit.

| Frage | Fundstelle in RFC 5545 |
|---|---|
| **Wie funktioniert `RRULE` im Detail?** | **§3.3.10** |
| Wie wird gefaltet und maskiert? | §3.1 |
| Wie wirkt `RANGE=THISANDFUTURE`? | §3.8.4.4 |
| Wie ist `VTIMEZONE` aufgebaut? | §3.6.5 |
| Welche Eigenschaften haben `VEVENT`, `VTODO`, `VJOURNAL`? | §3.6.1 bis §3.6.3 |
| Wie ist `VALARM` aufgebaut? | §3.6.6 |

## Links

| Link | Was dort steht |
|---|---|
| [ietf.org/rfc/rfc4791.txt](http://www.ietf.org/rfc/rfc4791.txt) | Maßgebliche Textfassung |
| [datatracker.ietf.org/doc/html/rfc4791](https://datatracker.ietf.org/doc/html/rfc4791) | HTML mit Querverweisen und Errata |
| [devguide.calconnect.org/caldav/](https://devguide.calconnect.org/caldav/) | CalDAV praktisch erklärt: Abläufe, Beispiele, Client-Eigenheiten |
| [devguide.calconnect.org](https://devguide.calconnect.org/) | **Der praktisch wichtigste Link dieses Dokuments.** Kein Normtext, sondern Kochbuch — Wiederholungsregeln, Zeitzonen, Synchronisation, Aufgaben. Behandelt genau die Stellen, an denen die RFCs schweigen und die Praxis zuschlägt. |
| [calconnect.org](https://www.calconnect.org/) | Das Calendaring and Scheduling Consortium. Hersteller stimmen sich hier ab und veranstalten Interoperabilitätstests. |
| [datatracker.ietf.org/wg/calext/](https://datatracker.ietf.org/wg/calext/) | Die aktive Arbeitsgruppe. Hier entstehen die Erweiterungen von morgen — derzeit JSCalendar und Aufgaben-Erweiterungen für `VTODO`. |

## Werkzeuge

| Werkzeug | Zweck |
|---|---|
| [CalDAVTester](https://github.com/apple/ccs-caldavtester) | Umfangreiche Testsuite von Apple für CalDAV und CardDAV. Abnahmekriterium. |
| Reale Clients | iOS, macOS, Thunderbird, DAVx⁵, Evolution, eM Client, Outlook CalDAV Synchronizer. Keine Testsuite ersetzt sie. |

## Typische Stolpersteine

| Symptom | Ursache |
|---|---|
| Termine erscheinen um Stunden verschoben | Floating Time gegen die falsche Zeitzone aufgelöst, oder `VTIMEZONE` nicht ausgewertet |
| Ganztägige Termine springen einen Tag | `VALUE=DATE` implizit in einen UTC-Zeitpunkt gewandelt |
| Serientermine fehlen in Zeitraumabfragen | Die Reihe wurde nicht entfaltet, oder die Tabellen aus §9.9 sind unvollständig umgesetzt |
| Endlosschleife bei der Synchronisation | Der Server hat den Inhalt verändert und trotzdem einen ETag zurückgegeben |
| Server hängt bei einem einzigen Upload | Eine `RRULE` ohne `COUNT` und `UNTIL`, ohne Iterationsgrenze entfaltet |
| Apple-Clients zeigen keine Änderungen | `CS:getctag` fehlt — nicht im RFC, aber praktisch erforderlich |

---

# Teil C — CardDAV: Adressbücher und Kontakte

## Was es ist

CardDAV überträgt das CalDAV-Modell auf Kontaktdaten: Ein Adressbuch ist eine WebDAV-Kollektion, deren Kindressourcen jeweils eine vCard enthalten. Suchabfragen laufen wieder über `REPORT`.

CardDAV ist **deutlich einfacher als CalDAV**: keine Wiederholungsregeln, keine Zeitzonen, kein Scheduling. Wer CalDAV umgesetzt hat, hat den größten Teil der Arbeit hinter sich.

## Normative Grundlage

| RFC | Inhalt | Verbindlichkeit |
|---|---|---|
| [6352](https://www.rfc-editor.org/rfc/rfc6352.txt) | CardDAV | **MUSS vollständig** |
| [6350](https://www.rfc-editor.org/rfc/rfc6350.txt) | vCard 4.0 | MUSS |
| [2426](https://www.rfc-editor.org/rfc/rfc2426.txt) | vCard 3.0 | MUSS — Interop-Zwang durch Apple-Clients |
| [2425](https://www.rfc-editor.org/rfc/rfc2425.txt) | MIME Directory Profile — Grundlage beider vCard-Fassungen | MUSS |
| [6473](https://www.rfc-editor.org/rfc/rfc6473.txt), [6474](https://www.rfc-editor.org/rfc/rfc6474.txt), [6715](https://www.rfc-editor.org/rfc/rfc6715.txt), [6869](https://www.rfc-editor.org/rfc/rfc6869.txt) | vCard-Erweiterungen | SOLL |
| [6351](https://www.rfc-editor.org/rfc/rfc6351.txt), [7095](https://www.rfc-editor.org/rfc/rfc7095.txt) | xCard, jCard | KANN |

## Was man wissen muss

**Es gibt kein `MKADDRESSBOOK`.** Anders als bei Kalendern legt man ein Adressbuch mit dem erweiterten `MKCOL` aus RFC 5689 an, mit `CARDDAV:addressbook` im `resourcetype`. Wer RFC 5689 nicht umgesetzt hat, kann keine Adressbücher anlegen. (RFC 6352 §5.2)

**Eine vCard je Ressource, `UID` eindeutig.** Analog zu CalDAV. (§5.1)

**Die Versionsfrage bestimmt das Verhalten.** Clients verlangen unterschiedliche vCard-Fassungen: iOS und macOS arbeiten mit 3.0, modernere Clients mit 4.0. Der Server muss beide beherrschen und umwandeln können.

Daraus folgt eine Feinheit, die man kennen muss: **Der ETag gehört zur gespeicherten Fassung, nicht zur ausgelieferten.** Zwei Clients, die dieselbe Ressource in verschiedenen Versionen abrufen, erhalten denselben ETag bei unterschiedlichen Bytes. Das ist beabsichtigt — der ETag kennzeichnet den Zustand der Ressource, nicht ihre Darstellung. (§6.3.2)

**Kontaktgruppen gibt es zweimal.** In vCard 4.0 über `KIND:group` mit `MEMBER`-Eigenschaften. In 3.0 gibt es das nicht, weshalb Apple `X-ADDRESSBOOKSERVER-KIND:group` und `X-ADDRESSBOOKSERVER-MEMBER` eingeführt hat. **Beide sind zu unterstützen** — ohne die Apple-Variante erscheint das Adressbuch auf iOS als fehlerhaft.

Der Server darf die Mitgliederliste **nicht** prüfen oder bereinigen. Verweise auf nicht vorhandene Kontakte müssen erhalten bleiben; sie können auf Objekte zeigen, die der Client noch nicht hochgeladen hat.

**Bilder sind das Speicherproblem.** `PHOTO` liegt in 3.0 als Base64 vor, in 4.0 als Data-URI. Fotos aus Telefon-Adressbüchern sind selten unter 256 KB. Ohne Verkleinerung wächst der Datenbestand um ein Vielfaches — und EXIF-Daten enthalten regelmäßig GPS-Koordinaten, die man nicht mitverteilen will.

**Textsuche über viele Kontakte braucht einen Index.** `addressbook-query` mit `text-match` über 50.000 Kontakte ist ohne vorbereiteten Suchindex nicht in vertretbarer Zeit zu beantworten — erst recht nicht, wenn die Datenbank über das Netz erreichbar ist.

## Frage → Fundstelle

| Frage | Fundstelle in RFC 6352 |
|---|---|
| Wie wird ein Adressbuch angelegt? | §5.2 |
| Was darf in einer Adressbuch-Kollektion liegen? | §5.1 |
| Welche Preconditions gelten bei `PUT`? | §6.3.2 |
| **Was gilt für ETags bei Versionskonvertierung?** | **§6.3.2** |
| Welche Kollektions-Properties gibt es? | §6.2.1 bis §6.2.3 — `addressbook-description`, `supported-address-data`, `max-resource-size` |
| Wo liegt `addressbook-home-set`? | §7.1.1 |
| Was ist `principal-address`? | §7.1.2 |
| Wie funktioniert `addressbook-query`? | §8.6, XML in §10.3 bis §10.5 |
| Wie funktioniert `addressbook-multiget`? | §8.7 |
| Wie schränke ich `address-data` ein? | §10.4 |
| Wie kombiniere ich Filter mit `allof` und `anyof`? | §10.5 |
| **Was tut der Server mit einem Element, das die Produktion nicht kennt?** | **§2 Regel 3 — hinzufügbar „anywhere"; die Pflicht dazu steht in RFC 4918 §17** |
| Welche Kollationen sind Pflicht? | §8.3 |
| Wie begrenze ich Ergebnismengen? | §8.6 — `limit`, `nresults` |
| Welche Sicherheitsfragen stellt CardDAV? | §14 |

| Frage | Fundstelle in RFC 6350 (vCard 4.0) |
|---|---|
| Welche Eigenschaften gibt es? | §6 |
| Wie ist `KIND:group` definiert? | §6.1.4 |
| Wie funktioniert `MEMBER`? | §6.6.5 |
| Wie wird `PHOTO` kodiert? | §6.2.4 |
| Wie sind Namen aufgebaut (`N`, `FN`)? | §6.2.1, §6.2.2 |

## Links

| Link | Was dort steht |
|---|---|
| [rfc-editor.org/rfc/rfc6352.txt](https://www.rfc-editor.org/rfc/rfc6352.txt) | Maßgebliche Textfassung |
| [datatracker.ietf.org/doc/html/rfc6352](https://datatracker.ietf.org/doc/html/rfc6352) | HTML mit Querverweisen und Errata |
| [devguide.calconnect.org/CardDAV/](https://devguide.calconnect.org/CardDAV/) | CardDAV praktisch erklärt |
| [devguide.calconnect.org/CardDAV/building-a-carddav-client/](https://devguide.calconnect.org/CardDAV/building-a-carddav-client/) | Anleitung zum Bau eines Clients. Auch für Serverentwickler wertvoll, weil sie beschreibt, was Clients erwarten. |
| [devguide.calconnect.org/CardDAV/libraries/](https://devguide.calconnect.org/CardDAV/libraries/) | Übersicht vorhandener vCard- und CardDAV-Bibliotheken. Nützlich zum Abgleich eigener Entscheidungen. |

**Hinweis:** Es gibt **keine** Entsprechung zu webdav.org für CardDAV — keine `carddav.org`, keine eigene Sammelseite. CardDAV entstand 2011, lange nachdem webdav.org zuletzt gepflegt wurde, und wird dort nicht geführt. Der CalConnect DevGuide ist der beste verfügbare Ersatz.

## Typische Stolpersteine

| Symptom | Ursache |
|---|---|
| iOS zeigt Gruppen nicht an | `X-ADDRESSBOOKSERVER-KIND` bei vCard 3.0 nicht unterstützt |
| Kontakte verlieren Angaben nach der Bearbeitung | Versionskonvertierung verlustbehaftet; unbekannte Eigenschaften verworfen statt als `X-` erhalten |
| Adressbuch lässt sich nicht anlegen | Erweitertes `MKCOL` nach RFC 5689 fehlt |
| Suche dauert Sekunden | Kein Suchindex; `text-match` läuft über alle Objekte |
| Datenbank wächst unerwartet | `PHOTO` unverkleinert gespeichert |
| Umlaut-Suche findet nichts | `i;unicode-casemap` nicht unterstützt, Client nutzt sie trotzdem |

---

# Teil D — Gremien und Sichtbarkeit

## Stand der Arbeitsgruppen

**Die WebDAV-Arbeitsgruppe der IETF ist abgeschlossen.** Ihr Status im Datatracker lautet „concluded"; spätere RFCs sprechen ausdrücklich von der „concluded WebDAV working group" (etwa RFC 5842). Eine Mitgliedschaft ist nicht möglich — es gibt nichts, dem man beitreten könnte.

Die Seite `webdav.org/wg/` beschreibt drei Arbeitsgruppen samt Beitrittsverfahren über Mailinglisten. Sie wurde zuletzt **im Mai 2000** geändert; die dort genannten Listen bei W3C nehmen keine Anmeldungen mehr entgegen.

**Aktiv ist CALEXT.** Diese IETF-Arbeitsgruppe ist ausdrücklich für CalDAV, iCalendar, iTIP, iMIP, vCard und CardDAV zuständig und arbeitet laufend an Erweiterungen. Für davServices ist sie das relevante Gremium.

Für den **WebDAV-Kern selbst** gibt es keine aktive Arbeitsgruppe. RFC 4918 ist stabil; Fehler werden über Errata beim RFC-Editor gemeldet.

| Link | Was dort steht |
|---|---|
| [datatracker.ietf.org/wg/calext/](https://datatracker.ietf.org/wg/calext/) | Die aktive Arbeitsgruppe: Entwürfe, Meilensteine, Vorsitzende |
| [ietf.org/mailman/listinfo/calsify](https://www.ietf.org/mailman/listinfo/calsify) | Ihre Mailingliste. **Eintragen genügt, um mitzuarbeiten** — die IETF kennt keine formale Mitgliedschaft und keine Gebühr. |
| [mailarchive.ietf.org/arch/browse/calsify/](https://mailarchive.ietf.org/arch/browse/calsify/) | Das Archiv. Vor einer Frage lohnt der Blick hinein; vieles ist dort schon diskutiert. |
| [datatracker.ietf.org/wg/webdav/about/](https://datatracker.ietf.org/wg/webdav/about/) | Die WebDAV-Arbeitsgruppe. Status: „concluded". |
| [webdav.org/wg/](http://www.webdav.org/wg/) | Historische Beschreibung, Stand Mai 2000. Nur noch von dokumentarischem Wert. |

## Wie davServices sichtbar wird

Die Projektliste auf `webdav.org/projects/` wurde zuletzt **im April 2003** geändert. Man erkennt es am Inhalt: Sie kennt Jakarta Slide, PyDAV und Adobe GoLive, aber weder sabre/dav noch Nextcloud, Radicale oder Baïkal. Eine Meldung dorthin schadet nicht, dürfte aber unbeantwortet bleiben.

Nach Wirksamkeit geordnet:

| Weg | Aufwand | Wirkung |
|---|---|---|
| **Packagist** | gering | Der Standardweg. Wer in PHP nach einer DAV-Bibliothek sucht, sucht dort. |
| **CalConnect DevGuide** | gering | Führt gepflegte Listen von Implementierungen und Bibliotheken. Beiträge über GitHub, ein Pull Request genügt. Die lebendigste kuratierte Liste im Umfeld. |
| **CALEXT-Mailingliste** | gering | Eintragen, mitlesen, bei Interoperabilitätsfragen beitragen. Wer dort sichtbar mitarbeitet, wird als Implementierer wahrgenommen. |
| **Awesome-Listen auf GitHub** | gering | Etwa `awesome-selfhosted`. Reichweite in der Selbsthosting-Gemeinde. |
| **CalConnect-Mitgliedschaft** | hoch, kostenpflichtig | Zugang zu Interoperabilitätsveranstaltungen, an denen die verbreiteten Clients teilnehmen. Nicht erforderlich, aber die zuverlässigste Art, Interop-Fehler früh zu finden. |
| **webdav.org/projects** | gering | Vollständigkeitshalber. Erwartung: keine Antwort. |
