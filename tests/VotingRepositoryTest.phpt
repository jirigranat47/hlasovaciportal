<?php

declare(strict_types=1);

namespace App\Tests;

use App\Model\VotingRepository;
use Tester\Assert;

$container = require __DIR__ . '/bootstrap.php';

class VotingRepositoryTest extends BaseTestCase
{
	private VotingRepository $repository;

	public function setUp(): void
	{
		$this->repository = $this->getService(VotingRepository::class);
		$this->cleanDatabase();
	}

	public function testGetDefaultMinVotingDuration(): void
	{
		$duration = $this->repository->getDefaultMinVotingDuration();
		Assert::type('int', $duration);
		Assert::true($duration >= 1);
	}

	public function testUnitMinVotingDuration(): void
	{
		$unitId = 99901;
		// Pro jednotku bez nastavení vrací výchozí hodnotu
		Assert::same($this->repository->getDefaultMinVotingDuration(), $this->repository->getUnitMinVotingDuration($unitId));

		// Uložíme specifické nastavení
		$this->repository->saveUnitSettings($unitId, [
			'min_voting_duration_hours' => 12,
		]);

		Assert::same(12, $this->repository->getUnitMinVotingDuration($unitId));
	}

	public function testCouncilMembers(): void
	{
		$unitId = 99902;
		$personId = 88801;

		Assert::false($this->repository->isCouncilMember($unitId, $personId));

		$this->repository->addCouncilMember($unitId, $personId, 'Bratr Sova', 'sova@skaut.cz');
		Assert::true($this->repository->isCouncilMember($unitId, $personId));

		$members = array_values($this->repository->getCouncilMembers($unitId));
		Assert::count(1, $members);
		Assert::same('Bratr Sova', $members[0]->full_name);

		$this->repository->removeCouncilMember($unitId, $personId);
		Assert::false($this->repository->isCouncilMember($unitId, $personId));
	}

	public function testPasswordEncryption(): void
	{
		$plain = 'MojeTajneHeslo123!';
		$encrypted = $this->repository->encryptPassword($plain);
		Assert::notSame($plain, $encrypted);
		Assert::same($plain, $this->repository->decryptPassword($encrypted));
	}

	public function testElectionCreationAndVoting(): void
	{
		$unitId = 99903;
		$personId = 88802;

		// 1. Vytvoření hlasování
		$futureDate = (new \DateTime())->modify('+72 hours')->format('Y-m-d H:i:s');
		$election = $this->repository->createElection(
			values: [
				'resolution_number' => '1/2027',
				'title' => 'Schválení rozpočtu 2027',
				'description' => 'Návrh vyrovnaného rozpočtu.',
				'end_date' => $futureDate,
			],
			unitId: $unitId,
			createdByPersonId: $personId,
			personName: 'Admin Test'
		);

		$electionId = (int)$election->id;
		Assert::same('draft', $election->status);
		Assert::same('1/2027', $election->resolution_number);

		// Ověříme možnosti
		$options = array_values($this->repository->getOptions($electionId));
		Assert::count(3, $options);

		// 2. Publikace hlasování
		$this->repository->publishElection($electionId, $personId, 'Admin Test');
		$election = $this->repository->getElection($electionId);
		Assert::same('published', $election->status);

		// 3. Hlasování
		Assert::false($this->repository->hasVoted($electionId, $personId));

		$proOption = $options[0];
		$voted = $this->repository->vote(
			electionId: $electionId,
			optionId: $proOption->id,
			personId: $personId,
			personName: 'Admin Test',
			roleName: 'Člen rady'
		);
		Assert::true($voted);

		Assert::true($this->repository->hasVoted($electionId, $personId));
		$userVote = $this->repository->getUserVote($electionId, $personId);
		Assert::notNull($userVote);
		Assert::same($proOption->id, $userVote->option_id);
	}

	public function testUnnotifiedPublishedElectionsAndReminder(): void
	{
		$unitId = 99904;
		$personId = 88803;

		// 1. Vytvoření aktivního usnesení v budoucnu
		$futureDate = (new \DateTime())->modify('+48 hours')->format('Y-m-d H:i:s');
		$el = $this->repository->createElection(
			values: [
				'resolution_number' => '2/2027',
				'title' => 'Test notifikací',
				'end_date' => $futureDate,
			],
			unitId: $unitId,
			createdByPersonId: $personId,
			personName: 'Admin Notif'
		);
		$elId = (int)$el->id;
		$this->repository->publishElection($elId, $personId, 'Admin Notif');

		// Po publikaci musí být v seznamu neodeslaných
		$unnotified = array_values($this->repository->getUnnotifiedPublishedElections($unitId));
		Assert::count(1, $unnotified);
		Assert::same($elId, (int)$unnotified[0]->id);

		// 2. Po odeslání upomínky se nastaví reminder_sent i notification_sent a tlačítko/výběr zmizí
		$this->repository->markElectionsReminderSent([$elId]);
		$reloaded = $this->repository->getElection($elId);
		Assert::same(1, (int)$reloaded->reminder_sent);
		Assert::same(1, (int)$reloaded->notification_sent);

		$unnotifiedAfterReminder = $this->repository->getUnnotifiedPublishedElections($unitId);
		Assert::count(0, $unnotifiedAfterReminder);

		// 3. Usnesení s vypršeným termínem se také nenabízí
		$pastDate = (new \DateTime())->modify('-2 hours')->format('Y-m-d H:i:s');
		$elPast = $this->repository->createElection(
			values: [
				'resolution_number' => '3/2027',
				'title' => 'Prošlé usnesení',
				'end_date' => $pastDate,
			],
			unitId: $unitId,
			createdByPersonId: $personId,
			personName: 'Admin Notif'
		);
		$elPastId = (int)$elPast->id;
		$this->repository->publishElection($elPastId, $personId, 'Admin Notif');

		$unnotifiedPast = $this->repository->getUnnotifiedPublishedElections($unitId);
		Assert::count(0, $unnotifiedPast);
	}

	public function testLoginLogsFilteredByPersonId(): void
	{
		// Zalogujeme přihlášení pro osobu 1001 (dvě různé jednotky)
		$this->repository->logUserLogin(1001, 'jan_novak', 'Jan Novak', 123, 'Středisko 123', 'Vedoucí', '127.0.0.1', 'Mozilla', 'login');
		$this->repository->logUserLogin(1001, 'jan_novak', 'Jan Novak', 456, 'Okres 456', 'Činovník', '127.0.0.1', 'Mozilla', 'role_switch');

		// Zalogujeme přihlášení pro osobu 2002 (jednotka 123)
		$this->repository->logUserLogin(2002, 'petr_svoboda', 'Petr Svoboda', 123, 'Středisko 123', 'Člen', '127.0.0.2', 'Chrome', 'login');

		// 1. Audit jednotky 123 bez personId musí vrátit 2 záznamy (1001 i 2002)
		Assert::same(2, $this->repository->getLoginLogsCount(123));
		Assert::count(2, $this->repository->getLoginLogsFiltered(123));

		// 2. Osobní audit osoby 1001 musí vrátit 2 záznamy (napříč oběma jednotkami 123 i 456)
		Assert::same(2, $this->repository->getLoginLogsCount(null, null, 1001));
		$personLogs = array_values($this->repository->getLoginLogsFiltered(null, null, 50, 0, 1001));
		Assert::count(2, $personLogs);
		foreach ($personLogs as $l) {
			Assert::same(1001, (int)$l->person_id);
		}

		// 3. Osobní audit osoby 2002 musí vrátit pouze 1 záznam
		Assert::same(1, $this->repository->getLoginLogsCount(null, null, 2002));
		$person2Logs = array_values($this->repository->getLoginLogsFiltered(null, null, 50, 0, 2002));
		Assert::count(1, $person2Logs);
		Assert::same(2002, (int)$person2Logs[0]->person_id);
	}

	public function testRecordAutoAbstainVotesAndCouncilChange(): void
	{
		$unitId = 99905;
		$this->repository->addCouncilMember($unitId, 101, 'Člen 1', 'c1@skaut.cz');
		$this->repository->addCouncilMember($unitId, 102, 'Člen 2', 'c2@skaut.cz');
		$this->repository->addCouncilMember($unitId, 103, 'Člen 3', 'c3@skaut.cz');

		$pastDate = (new \DateTime())->modify('-1 hour')->format('Y-m-d H:i:s');
		$el = $this->repository->createElection(
			values: [
				'resolution_number' => '4/2027',
				'title' => 'Test automatického zdržení se',
				'end_date' => $pastDate,
			],
			unitId: $unitId,
			createdByPersonId: 101,
			personName: 'Člen 1'
		);
		$elId = (int)$el->id;
		$this->repository->publishElection($elId, 101, 'Člen 1');

		$options = array_values($this->repository->getOptions($elId));
		$proOptId = null;
		$abstainOptId = null;
		foreach ($options as $opt) {
			if ($opt->title === 'Pro') {
				$proOptId = (int)$opt->id;
			} elseif ($opt->title === 'Zdržel se') {
				$abstainOptId = (int)$opt->id;
			}
		}

		// Člen 1 hlasuje Pro, Člen 2 Zdržel se, Člen 3 nehlasuje
		$this->repository->vote($elId, $proOptId, 101, 'Člen 1');
		$this->repository->vote($elId, $abstainOptId, 102, 'Člen 2');

		$added = $this->repository->recordAutoAbstainVotes($elId, $unitId, new \DateTime($pastDate));
		Assert::same(1, $added);

		// Opakované volání nesmí nic duplikovat
		Assert::same(0, $this->repository->recordAutoAbstainVotes($elId, $unitId, new \DateTime($pastDate)));

		// Uzavřeme hlasování
		$el->update(['status' => 'rejected']);

		// Změníme počet členů rady (přidáme 2 nové členy) – historický výsledek se nesmí změnit
		$this->repository->addCouncilMember($unitId, 104, 'Nový Člen 4', 'c4@skaut.cz');
		$this->repository->addCouncilMember($unitId, 105, 'Nový Člen 5', 'c5@skaut.cz');

		$outcomes = $this->repository->getElectionsOutcomes([$this->repository->getElection($elId)], $unitId);
		Assert::same(1, $outcomes[$elId]['pro']);
		Assert::same(0, $outcomes[$elId]['against']);
		Assert::same(2, $outcomes[$elId]['abstain']);
		Assert::same(3, $outcomes[$elId]['totalMembers']);

		$export = $this->repository->getClosedElectionsForExport($unitId);
		Assert::count(1, $export);
		Assert::same(2, $export[0]['abstain']);
		Assert::same(3, $export[0]['totalMembers']);
		Assert::contains('Člen 3: Zdržel se (nehlasoval)', $export[0]['votesDetails']);

		$results = $this->repository->getElectionResults($elId);
		Assert::false($results['votes'][101]['is_auto_abstain']);
		Assert::false($results['votes'][102]['is_auto_abstain']);
		Assert::true($results['votes'][103]['is_auto_abstain']);
	}
}

(new VotingRepositoryTest($container))->run();
