<?php

namespace App\Tests\Controller;

use App\Entity\Colis;
use App\Repository\CamionRepository;
use App\Repository\ClientRepository;
use App\Repository\ColisRepository;
use App\Repository\ExpeditionRepository;
use App\Repository\UserRepository;
use App\Security\IdChiffreur;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Chaque colis est rattaché au camion qui l'a ramassé ; étiquettes imprimables par camion et par expédition. */
final class ColisCamionTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testLeCamionDuChauffeurEstProposeEtObligatoire(): void
    {
        $this->connecter('ramassage');
        $boxer = static::getContainer()->get(CamionRepository::class)->findOneBy(['nom' => 'Peugeot Boxer 2']);

        $crawler = $this->client->request('GET', '/colis/nouveau');
        $this->assertResponseIsSuccessful();
        $this->assertSame((string) $boxer->getId(), $crawler->filter('select[name="colis[camion]"] option[selected]')->attr('value'), 'Camion du chauffeur connecté pré-choisi.');

        // Sans camion : refusé.
        $valeurs = $this->valeurs($crawler);
        $valeurs['colis']['camion'] = '';
        $this->client->request('POST', '/colis/nouveau', $valeurs);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('body', 'Choisissez le camion qui a ramassé le colis.');

        // Avec camion : enregistré et rattaché.
        $valeurs['colis']['camion'] = $boxer->getId();
        $this->client->request('POST', '/colis/nouveau', $valeurs);
        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertSelectorTextContains('body', 'Peugeot Boxer 2');
        $id = static::getContainer()->get(IdChiffreur::class)->decode(preg_replace('#.*/colis/([A-Za-z0-9_-]{22}).*#', '$1', $this->client->getRequest()->getUri()));
        $this->assertSame($boxer->getId(), static::getContainer()->get(ColisRepository::class)->find($id)->getCamion()?->getId());
    }

    public function testEtiquettesParCamionEtParExpedition(): void
    {
        $container = static::getContainer();
        $em = $container->get('doctrine')->getManager();
        $sprinter = $container->get(CamionRepository::class)->findOneBy(['nom' => 'Sprinter']);
        $colis = $container->get(ColisRepository::class)->createQueryBuilder('c')->andWhere('c.expedition IS NOT NULL')->setMaxResults(1)->getQuery()->getSingleResult();
        $expedition = $colis->getExpedition();
        $avant = $colis->getCamion();
        $colis->setCamion($sprinter);
        $em->flush();

        try {
            $this->connecter('admin');
            $hidCamion = $this->hid($sprinter->getId());
            $hidExpedition = $this->hid($expedition->getId());

            // Liste des colis : filtre expédition + camion, repris par le bouton d'impression.
            $crawler = $this->client->request('GET', '/colis', ['expedition' => $hidExpedition, 'camion' => $hidCamion]);
            $this->assertResponseIsSuccessful();
            $this->assertSelectorExists('select[name="camion"] option[selected]');
            $this->assertSelectorTextContains('tbody', $colis->getNumeroSuivi());
            foreach ($crawler->filter('tbody tr') as $ligne) {
                $this->assertStringContainsString('Sprinter', $ligne->textContent);
            }
            $this->assertSame($hidCamion, $crawler->filter('#modal-etiquettes input[name="camion"]')->attr('value'));
            $this->assertSame($hidExpedition, $crawler->filter('#modal-etiquettes input[name="expedition"]')->attr('value'));
            $this->assertSelectorTextContains('#modal-etiquettes', 'camion Sprinter');

            $this->client->request('GET', '/colis/etiquettes.pdf', ['expedition' => $hidExpedition, 'camion' => $hidCamion, 'format' => 'a6']);
            $this->assertResponseIsSuccessful();
            $this->assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());

            // Fiche expédition : choix du camion dans l'impression des étiquettes.
            $this->client->request('GET', '/expeditions/'.$hidExpedition);
            $this->assertSelectorExists('#modal-etiquettes select[name="camion"] option[value="'.$hidCamion.'"]');
            $this->client->request('GET', '/expeditions/'.$hidExpedition.'/etiquettes.pdf', ['camion' => $hidCamion, 'format' => 'a6']);
            $this->assertResponseIsSuccessful();
            $this->assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));

            // Camion sans colis dans cette expédition : retour à la fiche avec un message.
            $vide = $container->get(CamionRepository::class)->findOneBy(['nom' => '20 m³']);
            $this->client->request('GET', '/expeditions/'.$hidExpedition.'/etiquettes.pdf', ['camion' => $this->hid($vide->getId())]);
            $this->assertResponseRedirects();
        } finally {
            $colis = $container->get(ColisRepository::class)->find($colis->getId());
            $colis->setCamion($avant ? $em->getReference($avant::class, $avant->getId()) : null);
            $em->flush();
        }
    }

    /** Champs d'un colis valide (le colis peut exister déjà : doublon confirmé). */
    private function valeurs($crawler): array
    {
        $valeurs = $crawler->selectButton('Enregistrer le colis')->form()->getPhpValues();
        $valeurs['colis']['client'] = static::getContainer()->get(ClientRepository::class)->findOneBy([])->getId();
        $valeurs['colis']['destinataireNom'] = 'Awa Camion';
        $valeurs['colis']['destinataireTelephone'] = '76 44 55 66';
        $valeurs['colis']['typeExpedition'] = 'standard';
        $valeurs['colis']['articles'] = [['typeMarchandise' => 'Vêtements', 'quantite' => '1', 'prix' => '50', 'observations' => '']];
        $valeurs['confirmer_doublon'] = '1';

        return $valeurs;
    }

    private function connecter(string $login): void
    {
        $this->client->loginUser(static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $login]));
    }

    private function hid(int $id): string
    {
        return static::getContainer()->get(IdChiffreur::class)->encode($id);
    }
}
