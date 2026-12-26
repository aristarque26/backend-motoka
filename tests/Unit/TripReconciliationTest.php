<?php

namespace Tests\Unit;

use App\Models\Course;
use App\Services\TripReconciliation;
use Tests\TestCase;

class TripReconciliationTest extends TestCase
{
    public function test_discounts_are_informational_and_do_not_reduce_net_twice(): void
    {
        $trip=new Course();
        $trip->forceFill(['Idcource'=>12,'PrixReel'=>800,'montant_agence'=>600,'montant_chauffeur'=>200]);
        $ticket=['annule_le'=>null,'expire_le'=>null,'devise'=>'CDF','nombre_sieges'=>1,'billet'=>'issued'];
        $trip->setRelation('passagers',collect([
            (object)(['tarif_unitaire'=>800,'tarif_paye'=>500,'avantage'=>['remise'=>20000]]+$ticket),
            (object)(['tarif_unitaire'=>0,'tarif_paye'=>0,'avantage'=>['remise'=>100000]]+$ticket),
        ]));
        $trip->setRelation('colis',collect());
        $report=(new TripReconciliation())->report($trip);
        $cdf=$report['devises']->CDF;
        $this->assertSame(120000,$cdf['remises']);
        $this->assertSame(100000,$cdf['valeur_offerts']);
        $this->assertSame(80000,$cdf['attendu']);
        $this->assertSame(30000,$cdf['reste']);
        $this->assertSame(0,$report['ecart_cdf']);
        $this->assertSame(60000,$report['agence_cdf']);
    }

    public function test_currencies_pending_legacy_refunds_and_non_cash_balances(): void
    {
        $trip = new Course();
        $trip->forceFill(['Idcource'=>12,'PrixReel'=>500,'montant_agence'=>450,'montant_chauffeur'=>50]);
        $ticket = ['annule_le'=>null,'expire_le'=>null,'devise'=>'CDF','tarif_unitaire'=>200,'tarif_paye'=>250,'nombre_sieges'=>2,'billet'=>'issued'];
        $parcel = ['devise'=>'CDF','prix'=>100,'paye_centimes'=>3500,'payeur'=>'partage','reprise_paiement'=>['centimes'=>1500]];
        $trip->setRelation('passagers',collect([(object)$ticket,(object)(['annule_le'=>true]+$ticket),
            (object)(['billet'=>null]+$ticket),(object)(['expire_le'=>true]+$ticket)]));
        $trip->setRelation('colis',collect([(object)$parcel,(object)(['devise'=>'USD','payeur'=>null,'prix'=>'1.23']+$parcel)]));
        $service = new TripReconciliation();
        $report = $service->report($trip);
        $cdf = $report['devises']->CDF;
        $this->assertSame(2,$report['en_attente']);
        $this->assertSame(50000,$cdf['attendu']);
        $this->assertSame(28500,$cdf['paye']);
        $this->assertSame(1500,$cdf['reprise']);
        $this->assertSame(21500,$cdf['reste']);
        $this->assertSame(0,$report['ecart_cdf']);
        $this->assertTrue($report['justifier']);
        $this->assertSame(123,$report['devises']->USD['inconnu']);
        $this->assertSame(0,$report['devises']->USD['reste']);
        $trip->colis->first()->paye_centimes -= 1000;
        $fresh = $service->report($trip);
        $this->assertNotSame($report['version'],$fresh['version']);
        $this->assertSame(22500,$fresh['devises']->CDF['reste']);
    }
}
