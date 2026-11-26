<?php

namespace App\Tests\Controller;

use App\Entity\Appel;
use App\Enum\StatutRamassage;
use App\Repository\AppelRepository;
use App\Repository\CamionRepository;
use App\Repository\ClientRepository;
use App\Repository\UserRepository;
use App\Security\IdChiffreur;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Registre des appels → planning des ramassages (camions, chauffeurs, « À planifier »). */
final class RegistreAppelsTest extends WebTestCase
{
    private const TELEPHONE = '07 58 31 92 46';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        $db = static::getContainer()->get(Connection::class);
        if ($ids = $db->fetchFirstColumn('SELECT id FROM client WHERE telephone = ?', [self::TELEPHONE])) {
            $db->executeStatement('DELETE FROM appel WHERE client_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
            $db->executeStatement('DELETE FROM ramassage WHERE client_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
            $db->executeStatement('DELETE FROM client WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        }
        parent::tearDown();
    }

    public function testAppelConfirmeAvecDateDevientUnRamassageDuCamion(): void
    {
        $this->connecter('ramassage');
        $boxer = static::getContainer()->get(CamionRepository::class)->findOneBy(['nom' => 'Peugeot Boxer 2']);

        $crawler = $this->client->request('GET', '/appels');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.registre-onglets', 'Peugeot Boxer 2');
        $this->assertSelectorTextContains('.registre-onglets', '👤 Moussa');
        $this->assertSelectorNotExists('[name="appel[utilisateur]"]');
        $jour = (new \DateTimeImmutable('+3 days'))->format('Y-m-d');
        $this->client->submit($crawler->selectButton("Enregistrer l'appel")->form(), [
            'appel[nom]' => 'Traoré', 'appel[prenom]' => 'Mamadou', 'appel[telephone]' => self::TELEPHONE,
            'appel[codePostal]' => '77184', 'appel[ville]' => 'Émerainville', 'appel[adresse]' => '2 allée des Belles Histoires',
            'appel[estimation]' => '250', 'appel[commentaire]' => 'Une télé',
            'appel[camion]' => (string) $boxer->getId(), 'appel[dateRamassage]' => $jour.'T14:30', 'appel[confirme]' => '1',
        ]);
        $this->assertResponseRedirects('/appels');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-success', 'Ramassage au planning le');
        // Affecté à un camion : visible dans « Tous les appels en cours » et sous son camion, pas dans « Sans camion ».
        $this->assertSelectorTextContains('#registre-liste', 'Mamadou TRAORÉ');
        $this->client->request('GET', '/appels', ['camion' => static::getContainer()->get(IdChiffreur::class)->encode($boxer->getId())]);
        $this->assertSelectorTextContains('#registre-liste', 'Mamadou TRAORÉ');
        $this->client->request('GET', '/appels', ['vue' => 'sans_camion']);
        $this->assertSelectorTextNotContains('#registre-liste', 'Mamadou TRAORÉ');

        $appel = $this->appel();
        $this->assertSame(25000, $appel->getEstimation());
        $this->assertSame('ramassage', $appel->getUtilisateur()->getUserIdentifier(), 'Personne connectée, sans champ à choisir');
        $this->assertNotNull($appel->getClient()->getId(), 'Fiche client créée');
        $this->assertSame('Émerainville', $appel->getClient()->getVille());
        $ramassage = $appel->getRamassage();
        $this->assertSame(StatutRamassage::Confirme, $ramassage->getStatut());
        $this->assertSame($jour.' 14:30', $ramassage->getDatePrevue()->format('Y-m-d H:i'));
        $this->assertSame('Peugeot Boxer 2', $ramassage->getCamion()->getNom());
        $this->assertSame('ramassage', $ramassage->getAgent()->getUserIdentifier(), 'Chauffeur du camion');
        $this->assertStringContainsString('Une télé', $ramassage->getCommentaire());
        $this->assertStringContainsString('77184 Émerainville', $ramassage->getAdresse());

        // Planning : couleur et filtre du camion.
        $hidCamion = static::getContainer()->get(IdChiffreur::class)->encode($boxer->getId());
        $this->client->request('GET', '/ramassages/evenements.json', ['start' => $jour, 'end' => (new \DateTimeImmutable($jour.' +1 day'))->format('Y-m-d'), 'camion' => $hidCamion]);
        $evenements = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertCount(1, array_filter($evenements, fn ($e) => str_contains($e['title'], 'TRAORÉ')));
        $this->assertSame('#F2994A', $evenements[array_key_first(array_filter($evenements, fn ($e) => str_contains($e['title'], 'TRAORÉ')))]['borderColor']);

        // Feuille de route du camion.
        $this->client->request('GET', '/ramassages/export.pdf', ['camion' => $hidCamion, 'du' => $jour, 'au' => $jour]);
        $this->assertResponseIsSuccessful();
        $this->assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
    }

    public function testConfirmeSansDateAPlanifierPuisDateAjouteeEtRetiree(): void
    {
        $this->connecter('ramassage');
        $crawler = $this->client->request('GET', '/appels');
        $this->client->submit($crawler->selectButton("Enregistrer l'appel")->form(), [
            'appel[nom]' => 'Sissoko', 'appel[prenom]' => 'Fanta', 'appel[telephone]' => self::TELEPHONE,
            'appel[codePostal]' => '94240', 'appel[ville]' => "L'Haÿ-les-Roses", 'appel[confirme]' => '1',
        ]);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-success', 'À planifier');

        $this->client->request('GET', '/ramassages');
        $this->assertSelectorTextContains('.card.border-warning', 'Fanta SISSOKO');

        $this->client->request('GET', '/appels', ['vue' => 'a_planifier']);
        $this->assertSelectorTextContains('#registre-liste', 'Fanta SISSOKO');

        // La date est fixée : le ramassage arrive au planning.
        $id = static::getContainer()->get(IdChiffreur::class)->encode($this->appel()->getId());
        $crawler = $this->client->request('GET', '/appels/'.$id);
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), ['appel[dateRamassage]' => (new \DateTimeImmutable('+2 days'))->format('Y-m-d').'T10:00']);
        $ramassageId = $this->appel()->getRamassage()?->getId();
        $this->assertNotNull($ramassageId);

        // Remis en attente depuis le tableau : le ramassage aussi.
        $crawler = $this->client->request('GET', '/appels', ['q' => '0758319246']);
        $this->assertSelectorTextContains('#registre-liste', 'Fanta SISSOKO', 'Recherche par téléphone sans espaces');
        $this->client->submit($crawler->filter('#registre-liste form[action$="/confirmer"]')->form());
        $this->assertFalse($this->appel()->isConfirme());
        $this->assertSame(StatutRamassage::EnAttente, $this->appel()->getRamassage()->getStatut());

        // Date effacée : le rendez-vous à faire disparaît du planning.
        $crawler = $this->client->request('GET', '/appels/'.$id);
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), ['appel[dateRamassage]' => '']);
        $this->assertNull($this->appel()->getRamassage());
        $this->assertSame(0, (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM ramassage WHERE id = ?', [$ramassageId]));
    }

    public function testClientChoisiDansLaBase(): void
    {
        $this->connecter('ramassage');
        // Un client sans appel en cours (sinon son numéro serait refusé comme doublon).
        $appels = static::getContainer()->get(AppelRepository::class);
        $connu = current(array_filter(static::getContainer()->get(ClientRepository::class)->findBy([], ['nom' => 'DESC']), fn ($c) => !$appels->enCoursAuTelephone($c->getTelephone())));
        $avant = static::getContainer()->get(ClientRepository::class)->count([]);

        // « Client de la base » sans choisir de client : refusé.
        $crawler = $this->client->request('GET', '/appels');
        $form = $crawler->selectButton("Enregistrer l'appel")->form();
        $form['appel[modeClient]']->select('existant');
        $this->client->submit($form, ['appel[codePostal]' => '75010', 'appel[ville]' => 'Paris']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('body', 'Choisissez le client dans la liste');

        // Client choisi : l'appel reprend ses nom et coordonnées, aucune nouvelle fiche.
        $form = $this->client->getCrawler()->selectButton("Enregistrer l'appel")->form();
        $form['appel[modeClient]']->select('existant');
        $this->client->submit($form, ['appel[client]' => (string) $connu->getId(), 'appel[nom]' => '', 'appel[telephone]' => '', 'appel[codePostal]' => '', 'appel[ville]' => '', 'appel[commentaire]' => 'Choisi dans la base']);
        $this->assertResponseRedirects('/appels');
        $appel = static::getContainer()->get(AppelRepository::class)->findOneBy(['commentaire' => 'Choisi dans la base']);
        $this->assertSame($connu->getId(), $appel->getClient()->getId());
        $this->assertSame($connu->getNom(), $appel->getNom());
        $this->assertSame($connu->getTelephone(), $appel->getTelephone());
        $this->assertSame($avant, static::getContainer()->get(ClientRepository::class)->count([]));
        static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM appel WHERE id = ?', [$appel->getId()]);
    }

    public function testClientConnuExportEtDroits(): void
    {
        $this->connecter('ramassage');
        $connu = static::getContainer()->get(ClientRepository::class)->findOneBy([]);
        $this->client->request('GET', '/appels/client.json', ['telephone' => '+33 '.ltrim($connu->getTelephone(), '0')]);
        $this->assertSame($connu->getNom(), json_decode((string) $this->client->getResponse()->getContent(), true)['client']['nom']);

        $this->client->request('GET', '/appels', ['export' => 'csv']);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('spreadsheetml', (string) $this->client->getResponse()->headers->get('Content-Type'));

        // Un appel pris par quelqu'un d'autre : l'agent ne peut pas le supprimer, l'administrateur oui.
        $appel = static::getContainer()->get(AppelRepository::class)->findOneBy([]);
        $hid = static::getContainer()->get(IdChiffreur::class)->encode($appel->getId());
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE appel SET utilisateur_id = (SELECT id FROM utilisateur WHERE username = ?) WHERE id = ?', ['admin', $appel->getId()]);
        $this->client->request('POST', '/appels/'.$hid.'/supprimer');
        $this->assertResponseStatusCodeSame(403);

        // Le représentant pays n'a pas accès au registre.
        $this->connecter('bamako');
        $this->client->request('GET', '/appels');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testDemandeDuSiteDansLeRegistre(): void
    {
        $crawler = $this->client->request('GET', '/ramassage', server: ['HTTP_HOST' => 'sotrama.net']);
        $form = $crawler->selectButton('Envoyer ma demande')->form();
        $form['consentement']->tick();
        $this->client->submit($form, [
            'prenom' => 'Awa', 'nom' => 'Keita', 'telephone' => self::TELEPHONE, 'adresse' => '3 rue Jean Jaurès',
            'code_postal' => '93200', 'ville' => 'Saint-Denis', 'destination' => 'mali',
            'date' => $crawler->filter('input[name="date"]')->attr('value'), 'colis' => '3 cartons',
        ]);
        $this->assertResponseRedirects('/ramassage/merci');
        // L'équipe est prévenue par e-mail (administrateurs et agents de ramassage ayant une adresse).
        $this->assertGreaterThanOrEqual(1, \count($this->getMailerMessages()));
        $this->assertEmailHtmlBodyContains($this->getMailerMessages()[0], 'Valider le rendez-vous');

        $appel = $this->appel();
        $this->assertSame(Appel::SOURCE_SITE, $appel->getSource());
        $this->assertFalse($appel->isConfirme());
        $this->assertSame(StatutRamassage::Demande, $appel->getRamassage()->getStatut());

        // Validée dans le planning : l'appel passe à « confirmé ».
        $this->client->getCookieJar()->clear();
        $this->connecter('ramassage');
        $hid = static::getContainer()->get(IdChiffreur::class)->encode($appel->getRamassage()->getId());
        $crawler = $this->client->request('GET', 'http://localhost/ramassages/'.$hid);
        $this->client->submit($crawler->selectButton('Valider le rendez-vous')->form());
        $this->assertTrue($this->appel()->isConfirme());

        $this->client->request('GET', 'http://localhost/appels');
        $this->assertSelectorExists('#registre-liste .badge[title="Demande faite sur sotrama.net"]');
    }

    public function testNumeroDejaEnCoursRefuse(): void
    {
        $this->connecter('ramassage');
        $crawler = $this->client->request('GET', '/appels');
        $valeurs = ['appel[nom]' => 'Traoré', 'appel[prenom]' => 'Mamadou', 'appel[telephone]' => self::TELEPHONE,
            'appel[codePostal]' => '77184', 'appel[ville]' => 'Émerainville', 'appel[commentaire]' => 'Premier appel'];
        $this->client->submit($crawler->selectButton("Enregistrer l'appel")->form(), $valeurs);
        $this->assertResponseRedirects('/appels');

        // Même numéro écrit autrement : refusé tant que le premier appel est en cours.
        $crawler = $this->client->request('GET', '/appels');
        $this->client->submit($crawler->selectButton("Enregistrer l'appel")->form(), ['appel[telephone]' => '+33 7 58 31 92 46', 'appel[commentaire]' => 'Second appel'] + $valeurs);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('body', 'Ce numéro est déjà dans le registre');
        $this->assertNull(static::getContainer()->get(AppelRepository::class)->findOneBy(['commentaire' => 'Second appel']));

        // Modifier l'appel existant reste possible.
        $hid = static::getContainer()->get(IdChiffreur::class)->encode($this->appel()->getId());
        $crawler = $this->client->request('GET', '/appels/'.$hid);
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), ['appel[commentaire]' => 'Premier appel modifié']);
        $this->assertResponseRedirects('/appels');
    }

    public function testRamassageEffectueArchiveEtPdfDuCamion(): void
    {
        $this->connecter('ramassage');
        $boxer = static::getContainer()->get(CamionRepository::class)->findOneBy(['nom' => 'Peugeot Boxer 2']);
        $crawler = $this->client->request('GET', '/appels');
        $this->client->submit($crawler->selectButton("Enregistrer l'appel")->form(), [
            'appel[nom]' => 'Traoré', 'appel[prenom]' => 'Mamadou', 'appel[telephone]' => self::TELEPHONE,
            'appel[codePostal]' => '77184', 'appel[ville]' => 'Émerainville', 'appel[camion]' => (string) $boxer->getId(),
            'appel[dateRamassage]' => (new \DateTimeImmutable('+2 days'))->format('Y-m-d').'T10:00', 'appel[confirme]' => '1',
        ]);
        $this->assertResponseRedirects('/appels');

        // PDF du camion : le client y figure.
        $hidCamion = static::getContainer()->get(IdChiffreur::class)->encode($boxer->getId());
        $this->client->request('GET', '/appels/camion/'.$hidCamion.'.pdf');
        $this->assertResponseIsSuccessful();
        $this->assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));

        // Ramassage effectué : l'appel passe aux archives.
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE ramassage SET statut = ? WHERE id = ?', [StatutRamassage::Effectue->value, $this->appel()->getRamassage()->getId()]);
        $this->client->request('GET', '/appels', ['camion' => $hidCamion]);
        $this->assertSelectorTextNotContains('#registre-liste', 'Mamadou TRAORÉ');
        $this->client->request('GET', '/appels', ['vue' => 'archives']);
        $this->assertSelectorTextContains('#registre-liste', 'Mamadou TRAORÉ');
        $this->assertTrue($this->appel()->isArchive());

        // Archivé : le même numéro peut à nouveau être noté.
        $this->assertNull(static::getContainer()->get(AppelRepository::class)->enCoursAuTelephone(self::TELEPHONE));
    }

    public function testOrdreDePassageDuCamion(): void
    {
        $this->connecter('ramassage');
        $boxer = static::getContainer()->get(CamionRepository::class)->findOneBy(['nom' => 'Peugeot Boxer 2']);
        $hidCamion = static::getContainer()->get(IdChiffreur::class)->encode($boxer->getId());
        $tournee = fn () => array_map(fn (Appel $a) => $a->getNom(), static::getContainer()->get(AppelRepository::class)->enCoursDuCamion($boxer->getId()));

        // Deux clients pour le camion.
        foreach ([['Premier', '07 58 31 92 46'], ['Second', '07 58 31 92 47']] as [$nom, $tel]) {
            $crawler = $this->client->request('GET', '/appels');
            $this->client->submit($crawler->selectButton("Enregistrer l'appel")->form(), [
                'appel[nom]' => $nom, 'appel[telephone]' => $tel, 'appel[codePostal]' => '75010', 'appel[ville]' => 'Paris',
                'appel[camion]' => (string) $boxer->getId(), 'appel[estimation]' => '100',
            ]);
            $this->assertResponseRedirects('/appels');
        }
        $avant = $tournee();
        $second = static::getContainer()->get(AppelRepository::class)->findOneBy(['nom' => 'SECOND']) ?? static::getContainer()->get(AppelRepository::class)->findOneBy(['nom' => 'Second']);

        // Le second passe avant le premier : l'ordre est enregistré et la liste le suit.
        $crawler = $this->client->request('GET', '/appels', ['camion' => $hidCamion]);
        $this->assertSelectorNotExists('#registre-liste th:contains("Payé")');
        $hid = static::getContainer()->get(IdChiffreur::class)->encode($second->getId());
        $this->client->submit($crawler->filter('form[action$="/'.$hid.'/deplacer"] input[value="haut"]')->closest('form')->form());
        $apres = $tournee();
        $this->assertLessThan(array_search($second->getNom(), $avant, true), array_search($second->getNom(), $apres, true));
        $this->assertNotNull(static::getContainer()->get(AppelRepository::class)->find($second->getId())->getOrdreTournee());

        // Flèches du tableau : appel en arrière-plan (sans recharger la page), réponse JSON.
        $crawler = $this->client->request('GET', '/appels', ['camion' => $hidCamion]);
        $tokenBas = $crawler->filter('form[action$="/'.$hid.'/deplacer"] input[name="_token"]')->first()->attr('value');
        $this->client->xmlHttpRequest('POST', '/appels/'.$hid.'/deplacer', ['_token' => $tokenBas, 'sens' => 'bas']);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['ok' => true], json_decode((string) $this->client->getResponse()->getContent(), true));
        $this->assertSame($avant, $tournee(), 'Redescendu : ordre de départ');

        // Le PDF du camion reprend cet ordre.
        $this->client->request('GET', '/appels/camion/'.$hidCamion.'.pdf');
        $this->assertResponseIsSuccessful();
        static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM appel WHERE telephone IN (?, ?)', ['07 58 31 92 46', '07 58 31 92 47']);
    }

    public function testTriEnCliquantSurLesTitres(): void
    {
        $this->connecter('ramassage');
        // Deux appels sans camion, créés par le test (noms extrêmes de l'alphabet).
        foreach ([['Zzorro', '07 58 31 92 48'], ['Aabbou', '07 58 31 92 49']] as [$nom, $tel]) {
            $crawler = $this->client->request('GET', '/appels');
            $this->client->submit($crawler->selectButton("Enregistrer l'appel")->form(), [
                'appel[nom]' => $nom, 'appel[telephone]' => $tel, 'appel[codePostal]' => '75010', 'appel[ville]' => 'Paris',
            ]);
            $this->assertResponseRedirects('/appels');
        }
        $position = function (string $sens): array {
            $crawler = $this->client->request('GET', '/appels', ['tri' => 'nom', 'sens' => $sens, 'par' => 500]);
            $this->assertResponseIsSuccessful();
            $noms = $crawler->filter('.registre-table tbody td.font-w600')->each(fn ($td) => mb_strtolower(trim($td->text())));

            return [array_search('aabbou', $noms, true), array_search('zzorro', $noms, true)];
        };
        [$a, $z] = $position('asc');
        $this->assertNotFalse($a);
        $this->assertLessThan($z, $a, 'Croissant : Aabbou avant Zzorro');
        [$a, $z] = $position('desc');
        $this->assertGreaterThan($z, $a, 'Décroissant : Zzorro avant Aabbou');

        // Le titre actif propose l'ordre inverse ; un tri inconnu est ignoré.
        $crawler = $this->client->request('GET', '/appels', ['tri' => 'nom', 'sens' => 'asc']);
        $this->assertStringContainsString('sens=desc', $crawler->filter('a.lien-tri.actif')->attr('href'));
        $this->client->request('GET', '/appels', ['tri' => 'a.id; DROP', 'sens' => 'asc']);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('a.lien-tri.actif');
        static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM appel WHERE telephone IN (?, ?)', ['07 58 31 92 48', '07 58 31 92 49']);
    }

    public function testRamassagePasseNonFaitResteAReprogrammer(): void
    {
        $this->connecter('ramassage');
        $crawler = $this->client->request('GET', '/appels');
        $this->client->submit($crawler->selectButton("Enregistrer l'appel")->form(), [
            'appel[nom]' => 'Traoré', 'appel[prenom]' => 'Mamadou', 'appel[telephone]' => self::TELEPHONE,
            'appel[codePostal]' => '77184', 'appel[ville]' => 'Émerainville',
            'appel[dateRamassage]' => (new \DateTimeImmutable('+1 day'))->format('Y-m-d').'T10:00',
        ]);
        $this->assertResponseRedirects('/appels');
        $this->assertFalse($this->appel()->isAReprogrammer());

        // Date passée sans ramassage effectué : toujours affiché, « À reprogrammer ».
        $db = static::getContainer()->get(Connection::class);
        $id = $this->appel()->getRamassage()->getId();
        $db->executeStatement('UPDATE ramassage SET date_prevue = ? WHERE id = ?', [(new \DateTimeImmutable('yesterday 10:00'))->format('Y-m-d H:i:s'), $id]);
        $this->assertFalse($this->appel()->isArchive());
        $this->assertTrue($this->appel()->isAReprogrammer());
        $this->client->request('GET', '/appels');
        $this->assertSelectorTextContains('#registre-liste', 'Mamadou TRAORÉ');
        $this->assertSelectorTextContains('#registre-liste', 'À reprogrammer');
        $this->client->request('GET', '/appels', ['vue' => 'a_reprogrammer']);
        $this->assertSelectorTextContains('#registre-liste', 'Mamadou TRAORÉ');

        // Ramassage effectué : archivé.
        $db->executeStatement('UPDATE ramassage SET statut = ? WHERE id = ?', [StatutRamassage::Effectue->value, $id]);
        $this->client->request('GET', '/appels');
        $this->assertSelectorTextNotContains('#registre-liste', 'Mamadou TRAORÉ');
        $this->client->request('GET', '/appels', ['vue' => 'archives']);
        $this->assertSelectorTextContains('#registre-liste', 'Mamadou TRAORÉ');
    }

    public function testLeTotalCorrespondAuxLignesDuTableau(): void
    {
        $this->connecter('admin');
        $crawler = $this->client->request('GET', '/appels', ['par' => 500]);
        $total = (int) $crawler->filter('.registre-compteur strong')->first()->text();
        $this->assertSame($total, $crawler->filter('.registre-table tbody tr')->reduce(fn ($tr) => !$tr->filter('.empty-state')->count())->count());
    }

    public function testBoutonTraiteArchiveEtRemetEnCours(): void
    {
        $this->connecter('ramassage');
        $crawler = $this->client->request('GET', '/appels');
        $this->client->submit($crawler->selectButton("Enregistrer l'appel")->form(), [
            'appel[nom]' => 'Traoré', 'appel[prenom]' => 'Mamadou', 'appel[telephone]' => self::TELEPHONE,
            'appel[codePostal]' => '77184', 'appel[ville]' => 'Émerainville', 'appel[confirme]' => '1',
            'appel[dateRamassage]' => (new \DateTimeImmutable('+2 days'))->format('Y-m-d').'T10:00',
        ]);
        $hid = static::getContainer()->get(IdChiffreur::class)->encode($this->appel()->getId());

        // Bouton « Traité » (appel en arrière-plan) : archivé, ramassage effectué, auteur noté.
        $crawler = $this->client->request('GET', '/appels');
        $form = $crawler->filter('form.js-traiter-appel[action$="/'.$hid.'/traiter"]')->first();
        $this->assertStringContainsString('passera aux Archives', $form->attr('data-confirm'));
        $token = $form->filter('input[name="_token"]')->attr('value');
        $this->client->xmlHttpRequest('POST', '/appels/'.$hid.'/traiter', ['_token' => $token]);
        $this->assertSame(['ok' => true, 'archive' => true], json_decode((string) $this->client->getResponse()->getContent(), true));
        $appel = $this->appel();
        $this->assertTrue($appel->isArchive());
        $this->assertSame('ramassage', $appel->getTraitePar()->getUserIdentifier());
        $this->assertSame(StatutRamassage::Effectue, $appel->getRamassage()->getStatut());
        $this->client->request('GET', '/appels');
        $this->assertSelectorTextNotContains('#registre-liste', 'Mamadou TRAORÉ');

        // Depuis les Archives : « Remettre en cours ».
        $crawler = $this->client->request('GET', '/appels', ['vue' => 'archives']);
        $this->assertSelectorTextContains('#registre-liste', 'Remettre en cours');
        $token = $crawler->filter('form.js-traiter-appel[action$="/'.$hid.'/traiter"] input[name="_token"]')->first()->attr('value');
        $this->client->xmlHttpRequest('POST', '/appels/'.$hid.'/traiter', ['_token' => $token]);
        $appel = $this->appel();
        $this->assertFalse($appel->isArchive());
        $this->assertSame(StatutRamassage::Confirme, $appel->getRamassage()->getStatut());

        // Jeton invalide : refusé.
        $this->client->xmlHttpRequest('POST', '/appels/'.$hid.'/traiter', ['_token' => 'faux']);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testArchivageDeLaSelectionEtFiltreParMotif(): void
    {
        $this->connecter('ramassage');
        $crawler = $this->client->request('GET', '/appels');
        $this->client->submit($crawler->selectButton("Enregistrer l'appel")->form(), [
            'appel[nom]' => 'Keïta', 'appel[prenom]' => 'Fanta', 'appel[telephone]' => self::TELEPHONE,
            'appel[codePostal]' => '77184', 'appel[ville]' => 'Émerainville',
        ]);
        $hid = static::getContainer()->get(IdChiffreur::class)->encode($this->appel()->getId());

        // Case à cocher dans la liste et bouton « Archiver la sélection ».
        $crawler = $this->client->request('GET', '/appels');
        $this->assertSelectorExists('#registre-liste input.js-lot-case[value="'.$hid.'"][form="appels-lot"]');
        $lot = $crawler->filter('form#appels-lot');
        $this->assertSame('archiver', $lot->filter('input[name="action"]')->attr('value'));
        $token = $lot->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/appels/lot', ['_token' => $token, 'action' => 'archiver', 'ids' => [$hid, 'invalide'], 'retour' => '/appels']);
        $this->assertResponseRedirects('/appels');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-success, .toast, body', '1 appel archivé');
        $appel = $this->appel();
        $this->assertTrue($appel->isArchive());
        $this->assertSame('ramassage', $appel->getTraitePar()->getUserIdentifier());

        // Archives : filtre par motif.
        $this->client->request('GET', '/appels', ['vue' => 'archives', 'motif' => 'traite', 'q' => 'Fanta']);
        $this->assertSelectorExists('select[name="motif"] option[value="traite"][selected]');
        $this->assertSelectorTextContains('#registre-liste', 'Fanta');
        $this->assertSelectorTextContains('#registre-liste', 'Archivé le');
        $this->client->request('GET', '/appels', ['vue' => 'archives', 'motif' => 'annule', 'q' => 'Fanta']);
        $this->assertSelectorTextNotContains('#registre-liste', 'Fanta');

        // Remise en cours de la sélection depuis les Archives.
        $crawler = $this->client->request('GET', '/appels', ['vue' => 'archives']);
        $this->assertSame('restaurer', $crawler->filter('form#appels-lot input[name="action"]')->attr('value'));
        $this->client->request('POST', '/appels/lot', ['_token' => $token, 'action' => 'restaurer', 'ids' => [$hid]]);
        $this->assertResponseRedirects('/appels');
        $this->assertFalse($this->appel()->isArchive());

        // Jeton invalide : rien ne change.
        $this->client->request('POST', '/appels/lot', ['_token' => 'faux', 'action' => 'archiver', 'ids' => [$hid]]);
        $this->assertFalse($this->appel()->isArchive());
    }

    private function connecter(string $login): void
    {
        $this->client->loginUser(static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $login]));
    }

    private function appel(): Appel
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $client = static::getContainer()->get(ClientRepository::class)->findOneBy(['telephone' => self::TELEPHONE]);

        return static::getContainer()->get(AppelRepository::class)->findOneBy(['client' => $client]);
    }
}
