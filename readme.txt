=== QuintessIA ===
Contributors: optimize360
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 2.3.7
License: GPLv2 or later

Par article : lecture du contenu, prompts à servir trouvés et notés selon la méthode prompt-finder, puis bloc « L'essentiel » et FAQ validés à la main.

== Description ==

1. Lecture de l'article publié (thème et constructeur de pages compris) : fiche de lecture avec question principale, faits et citations exactes, questions couvertes, données probablement datées.
2. Collecte des formulations réelles par levier, chacune avec sa source et sa preuve :
   * Search Console (gratuit) : requêtes de la page sur 16 mois, filtrées comme le bookmarklet « Filtre GEO GSC » (questions, 8 mots et plus) + marqueurs de décision + 15 requêtes têtes.
   * Bing Webmaster Tools (gratuit) : requêtes de la page.
   * DataForSEO LLM Mentions (à l'usage) : questions posées aux IA sur les sujets de la page, avec les sources citées.
   * Ahrefs Brand Radar (optionnel).
3. Regroupement par intention par le moteur de rédaction, prompts rédigés en langage naturel, étage BOFU / MOFU / TOFU, couverture par l'article, hypothèses de fan-out plafonnées.
4. Présence du site (cité, top 10 SEO, absent, inconnu), lecture de la citation (page alignée ou autre page du site), présence de 1 ou 2 concurrents avec leur page citée.
5. Score sur 100 : demande réelle 30, proximité de la décision 30, enjeu concurrentiel 25, capacité de l'article 15, +5 si deux sources se recoupent. Prompts de contrôle (site déjà cité) toujours conservés.
6. Rédaction du résumé et de la FAQ depuis l'article seul, orientée par les prompts retenus ; manques éditoriaux et angles concurrents listés à part.
7. Garde-fous : chiffres absents de l'article signalés ; validation bloquée tant que les données datées n'ont pas été vérifiées ; résumé repassé « à revoir » si l'article change ; rendu HTML côté serveur.
8. Coûts réels affichés à chaque analyse (tokens, dollars DataForSEO, unités Ahrefs estimées) ; export CSV des prompts pour Brand Radar ; revérification mensuelle et alerte e-mail.

== Coûts indicatifs ==

* Moteur (Claude Sonnet 5.5) : lecture + regroupement + rédaction ≈ 3 à 8 centimes par article.
* DataForSEO : 0,10 $ par sujet + 0,001 $ par ligne (3 sujets × 30 lignes ≈ 0,39 $).
* Ahrefs : 22 unités par ligne renvoyée, 50 au minimum par requête.
* Search Console et Bing : gratuits.

== Installation ==

1. Téléverser le zip, activer.
2. Réglages > QuintessIA : renseigner les sources voulues, le moteur, puis « Tester les sources ».
3. Dans un contenu publié : « Lire l'article et analyser les prompts », puis « Générer le résumé ». Relire, valider, afficher.
