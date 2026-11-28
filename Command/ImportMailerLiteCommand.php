<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\LeadBundle\Model\TagModel;
use MauticPlugin\MauticMailerLiteImportBundle\Import\ApiSource;
use MauticPlugin\MauticMailerLiteImportBundle\Import\ContactSnapshot;
use MauticPlugin\MauticMailerLiteImportBundle\Import\FileSource;
use MauticPlugin\MauticMailerLiteImportBundle\Import\Plan;
use MauticPlugin\MauticMailerLiteImportBundle\Import\Planner;
use MauticPlugin\MauticMailerLiteImportBundle\Import\Report;
use MauticPlugin\MauticMailerLiteImportBundle\Import\Slug;
use MauticPlugin\MauticMailerLiteImportBundle\Import\Subscriber;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'mautic:mailerlite:import', description: 'Importuje (i ponownie synchronizuje) subskrybentów MailerLite do Mautica: pola, grupy, segmenty, statusy, statystyki.')]
class ImportMailerLiteCommand extends Command
{
    use LockableTrait;

    /** Domyślne odpowiedniki pól standardowych MailerLite. */
    private const DEFAULT_MAP = [
        'name'      => 'firstname',
        'last_name' => 'lastname',
        'company'   => 'company',
        'city'      => 'city',
        'state'     => 'state',
        'z_i_p'     => 'zipcode',
        'country'   => 'country',
        'phone'     => 'phone',
    ];

    public function __construct(
        private LeadModel $leadModel,
        private ListModel $listModel,
        private TagModel $tagModel,
        private FieldModel $fieldModel,
        private DoNotContact $dncModel,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Tryb próbny: niczego nie zapisuje, tylko liczy i raportuje.')
            ->addOption('file', 'f', InputOption::VALUE_REQUIRED, 'Zamiast API czytaj eksport CSV/TSV z MailerLite.')
            ->addOption('key-file', null, InputOption::VALUE_REQUIRED, 'Plik z kluczem API (domyślnie $MAILERLITE_API_KEY albo ~/mautic/secrets/mailerlite-api-key).')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'Statusy z MailerLite, po przecinku.', implode(',', Subscriber::STATUSES))
            ->addOption('segment', null, InputOption::VALUE_REQUIRED, 'Alias statycznego segmentu Mautica dla aktywnych subskrybentów (pusty = bez segmentu).', 'newsletter-mailerlite')
            ->addOption('tag', 't', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Tagi dla aktywnych (domyślnie mailerlite, newsletter).')
            ->addOption('map', 'm', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Mapowanie pola: kluczML=aliasMautic (pusty alias = pomiń pole). Pseudo-pola: _id, _source, _sent…')
            ->addOption('overwrite', null, InputOption::VALUE_NONE, 'Nadpisuj wypełnione pola kontaktu wartościami z MailerLite (domyślnie tylko puste).')
            ->addOption('create-fields', null, InputOption::VALUE_NEGATABLE, 'Zakładaj w Mauticu brakujące pola ml_… dla pól MailerLite i statystyk.', true)
            ->addOption('group-segments', null, InputOption::VALUE_NEGATABLE, 'Zakładaj segmenty Mautica dla grup i segmentów MailerLite (filtr po tagu).', true)
            ->addOption('ml-segments', null, InputOption::VALUE_NEGATABLE, 'Pobieraj członkostwo w segmentach MailerLite (tagi ml-segment-…).', true)
            ->addOption('engagement', null, InputOption::VALUE_NEGATABLE, 'Tagi zaangażowania ml-klikal / ml-otwieral / ml-nieaktywny / ml-bez-wysylek.', true)
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Przetwórz najwyżej tylu subskrybentów (do testów).')
            ->addOption('batch', 'b', InputOption::VALUE_REQUIRED, 'Co ilu kontaktów czyścić pamięć Doctrine.', '100')
            ->addOption('report', 'r', InputOption::VALUE_REQUIRED, 'Zapisz raport CSV (wiersz na subskrybenta).')
            ->setHelp(<<<'TXT'
Ponowne uruchomienie nie tworzy dubli: kontakty są szukane po e-mailu.
Statusy unsubscribed / junk → Do Not Contact „wypisany”, bounced → „odbity”. Import nigdy nie zdejmuje blokad.
Zacznij od: mautic:mailerlite:import --dry-run --report=/tmp/ml.csv
TXT);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        if (!$this->lock()) {
            $io->error('Import już trwa w innym procesie.');

            return Command::FAILURE;
        }

        try {
            return $this->run2($input, $io, $dryRun);
        } catch (\Throwable $e) {
            $this->logger->error('MailerLite import: '.$e->getMessage(), ['exception' => $e]);
            $io->error($e->getMessage());

            return Command::FAILURE;
        } finally {
            $this->release();
        }
    }

    private function run2(InputInterface $input, SymfonyStyle $io, bool $dryRun): int
    {
        $statuses = array_values(array_intersect(Subscriber::STATUSES, array_map('trim', explode(',', strtolower((string) $input->getOption('status'))))));
        if ([] === $statuses) {
            throw new \InvalidArgumentException('Brak poprawnych statusów w --status (dozwolone: '.implode(', ', Subscriber::STATUSES).').');
        }
        $limit   = null !== $input->getOption('limit') ? max(1, (int) $input->getOption('limit')) : null;
        $batch   = max(10, (int) $input->getOption('batch'));
        $report  = new Report($input->getOption('report') ?: null);
        $started = microtime(true);

        $io->title('MailerLite → Mautic'.($dryRun ? ' (TRYB PRÓBNY — nic nie zostanie zapisane)' : ''));

        // 1. Źródło.
        $api        = null;
        $mlFields   = [];
        $membership = [];
        if ($file = $input->getOption('file')) {
            $source = (new FileSource((string) $file))->subscribers();
            $io->text('Źródło: plik '.$file);
        } else {
            $api = new ApiSource(ApiSource::createHttpClient($this->apiKey($input)));
            $mlFields = $api->fields();
            $groups   = $api->groups();
            $io->text(sprintf('Źródło: API MailerLite — %d pól, %d grup.', count($mlFields), count($groups)));
            if ($input->getOption('ml-segments')) {
                $segments   = $api->segments();
                $membership = $api->segmentMembership($segments);
                $io->text(sprintf('Segmenty MailerLite: %d (%s).', count($segments), implode(', ', array_column($segments, 'name')) ?: '—'));
            }
            $source = $api->subscribers($statuses);
        }

        // 2. Wczytaj subskrybentów (najpierw całość — potrzebna do mapowania pól z pliku i do raportu).
        $subs = [];
        foreach ($source as $sub) {
            if (is_string($sub)) {
                $report->invalid[] = $sub;
                continue;
            }
            if (!in_array($sub->status, $statuses, true)) {
                continue;
            }
            if ([] !== $membership || $input->getOption('ml-segments') && null !== $api) {
                $sub = $sub->withSegments($membership[$sub->email] ?? []);
            }
            // Ten sam adres w kilku statusach (rzadkie) — zostaje ostatni, ale blokada wygrywa z aktywnym.
            $prev = $subs[$sub->email] ?? null;
            if (null === $prev || 'active' === $prev->status) {
                $subs[$sub->email] = $sub;
            }
            if (null !== $limit && count($subs) >= $limit) {
                break;
            }
        }
        $io->text(sprintf('Subskrybentów do przetworzenia: %d, błędnych adresów: %d.', count($subs), count($report->invalid)));

        // 3. Mapowanie pól.
        $fieldMap = $this->buildFieldMap($input, $subs, $mlFields, $io, $dryRun, $report);

        // 4. Segment newslettera.
        $segmentAlias = trim((string) $input->getOption('segment'));
        $segmentId    = '' !== $segmentAlias ? $this->newsletterSegment($segmentAlias, $dryRun, $report) : null;

        // 5. Kontakty.
        $planner = new Planner(
            fieldMap: $fieldMap,
            baseTags: $input->getOption('tag') ?: ['mailerlite', 'newsletter'],
            overwrite: (bool) $input->getOption('overwrite'),
            engagement: (bool) $input->getOption('engagement'),
        );
        $repo     = $this->leadModel->getRepository();
        $conn     = $this->em->getConnection();
        $progress = $io->createProgressBar(count($subs));
        $n        = 0;
        $tagNames = ['group' => [], 'segment' => []];

        foreach ($subs as $sub) {
            foreach ($sub->groups ?? [] as $g) {
                $tagNames['group'][Planner::GROUP_PREFIX.Slug::make($g)] = $g;
            }
            foreach ($sub->segments ?? [] as $s) {
                $tagNames['segment'][Planner::SEGMENT_PREFIX.Slug::make($s)] = $s;
            }

            try {
                /** @var Lead|null $lead */
                $lead = $repo->findOneBy(['email' => $sub->email], ['id' => 'ASC']);
                $plan = $planner->plan($sub, null !== $lead ? $this->snapshot($lead, $segmentId) : null);
                $report->add($plan);
                if (!$dryRun && $plan->hasChanges()) {
                    $this->apply($plan, $lead, $sub, $segmentId, $conn);
                }
            } catch (\Throwable $e) {
                $report->errors[] = $sub->email.': '.$e->getMessage();
                $this->logger->error('MailerLite import '.$sub->email.': '.$e->getMessage(), ['exception' => $e]);
                if (!$this->em->isOpen()) {
                    throw new \RuntimeException('Doctrine zamknął połączenie po błędzie przy '.$sub->email.' — przerwano.', 0, $e);
                }
            }

            if (0 === ++$n % $batch) {
                $this->em->clear();
            }
            $progress->advance();
        }
        $progress->finish();
        $io->newLine(2);
        $this->em->clear();

        // 6. Segmenty Mautica dla grup i segmentów MailerLite.
        if ($input->getOption('group-segments')) {
            foreach (['group' => 'MailerLite grupa: ', 'segment' => 'MailerLite segment: '] as $kind => $label) {
                foreach ($tagNames[$kind] as $tag => $name) {
                    $this->tagSegment($tag, $label.$name, $dryRun, $report);
                }
            }
        }

        // 7. Podsumowanie.
        $report->close();
        $this->summary($io, $report, $dryRun, $api, microtime(true) - $started, $input->getOption('report'));

        return [] === $report->errors ? Command::SUCCESS : Command::FAILURE;
    }

    private function apiKey(InputInterface $input): string
    {
        $file = $input->getOption('key-file');
        if (null === $file) {
            $env = getenv('MAILERLITE_API_KEY');
            if (is_string($env) && '' !== trim($env)) {
                return trim($env);
            }
            $file = rtrim((string) getenv('HOME'), '/').'/mautic/secrets/mailerlite-api-key';
        }
        if (!is_readable((string) $file)) {
            throw new \RuntimeException('Brak klucza API MailerLite: ustaw MAILERLITE_API_KEY albo zapisz klucz w '.$file.' (chmod 600), albo użyj --file.');
        }
        $key = trim((string) file_get_contents((string) $file));
        if ('' === $key) {
            throw new \RuntimeException('Plik z kluczem API jest pusty: '.$file);
        }

        return $key;
    }

    /**
     * @param array<string, Subscriber>                       $subs
     * @param array<string, array{name: string, type: string}> $mlFields
     *
     * @return array<string, string>
     */
    private function buildFieldMap(InputInterface $input, array $subs, array $mlFields, SymfonyStyle $io, bool $dryRun, Report $report): array
    {
        $existing = array_change_key_case($this->fieldModel->getFieldList(false, true, ['isPublished' => true, 'object' => 'lead']));
        unset($existing['email']);

        // Klucze, które naprawdę mają wartości.
        $used = [];
        foreach ($subs as $s) {
            foreach ($s->fields as $k => $v) {
                $used[$k] = true;
            }
        }

        $map     = [];
        $explicit = [];
        foreach ((array) $input->getOption('map') as $pair) {
            if (!str_contains((string) $pair, '=')) {
                throw new \InvalidArgumentException('Zły format --map „'.$pair.'”: użyj kluczML=aliasMautic.');
            }
            [$k, $a]      = array_map('trim', explode('=', (string) $pair, 2));
            $explicit[$k] = $a;
        }

        $toCreate = [];
        foreach (array_keys($used + array_fill_keys(array_keys($mlFields), true)) as $key) {
            if (array_key_exists($key, $explicit)) {
                if ('' === $explicit[$key]) {
                    continue;
                }
                if (!isset($existing[strtolower($explicit[$key])])) {
                    throw new \InvalidArgumentException('--map '.$key.'='.$explicit[$key].': w Mauticu nie ma pola o tym aliasie.');
                }
                $map[$key] = strtolower($explicit[$key]);
                continue;
            }
            $default = self::DEFAULT_MAP[$key] ?? null;
            if (null !== $default && isset($existing[$default])) {
                $map[$key] = $default;
                continue;
            }
            if (!str_starts_with($key, '_') && isset($existing[strtolower($key)])) {
                $map[$key] = strtolower($key);
                continue;
            }
            $alias = substr('ml_'.Slug::make(ltrim($key, '_'), '_'), 0, 25);
            if (isset($existing[$alias])) {
                $map[$key] = $alias;
            } elseif (isset($used[$key]) && $input->getOption('create-fields')) {
                $toCreate[$key] = $alias;
            }
        }

        foreach ($toCreate as $key => $alias) {
            [$label, $type] = ApiSource::META_FIELDS[$key]
                ?? ['MailerLite: '.($mlFields[$key]['name'] ?? $key), match ($mlFields[$key]['type'] ?? 'text') {
                    'number' => 'number', 'date' => 'date', default => 'text',
                }];
            $report->notes[] = sprintf('%s pole „%s” (%s, %s) dla %s', $dryRun ? 'Założyłbym' : 'Zakładam', $label, $alias, $type, $key);
            if (!$dryRun) {
                $this->createField($alias, $label, $type, $key);
            }
            $map[$key] = $alias;
        }

        if ($io->isVerbose()) {
            $io->section('Mapowanie pól (MailerLite → Mautic)');
            $io->table(['MailerLite', 'Mautic'], array_map(null, array_keys($map), $map));
        }

        return $map;
    }

    private function createField(string $alias, string $label, string $type, string $key): void
    {
        $field = new LeadField();
        $field->setLabel($label);
        $field->setAlias($alias);
        $field->setType($type);
        $field->setObject('lead');
        $field->setGroup('core');
        $field->setIsPublished(true);
        $field->setIsListable(true);
        $field->setIsPubliclyUpdatable(false);
        if ('number' === $type) {
            $field->setProperties(['roundmode' => 4, 'scale' => str_ends_with($key, '_rate') ? 1 : 0]);
        }
        $this->fieldModel->saveEntity($field);
        if ($field->getAlias() !== $alias) {
            throw new \RuntimeException(sprintf('Mautic zmienił alias pola %s na %s — dodaj --map %s=%s i uruchom ponownie.', $alias, $field->getAlias(), $key, $field->getAlias()));
        }
        $this->logger->info('MailerLite import: utworzono pole '.$alias);
    }

    private function newsletterSegment(string $alias, bool $dryRun, Report $report): ?int
    {
        $list = $this->listModel->getRepository()->findOneBy(['alias' => $alias]);
        if ($list instanceof LeadList) {
            return (int) $list->getId();
        }
        $report->notes[] = ($dryRun ? 'Założyłbym' : 'Zakładam').' statyczny segment „Newsletter (MailerLite)” ('.$alias.')';
        if ($dryRun) {
            return null;
        }
        $list = new LeadList();
        $list->setName('Newsletter (MailerLite)');
        $list->setPublicName('Newsletter');
        $list->setAlias($alias);
        $list->setDescription('Aktywni subskrybenci z MailerLite (komenda mautic:mailerlite:import).');
        $list->setIsPublished(true);
        $list->setIsGlobal(false);
        $list->setFilters([]);
        $this->listModel->saveEntity($list);

        return (int) $list->getId();
    }

    private function snapshot(Lead $lead, ?int $segmentId): ContactSnapshot
    {
        $tags = [];
        foreach ($lead->getTags() as $t) {
            $tags[] = $t->getTag();
        }
        $inSegment = false;
        if (null !== $segmentId) {
            $inSegment = (bool) $this->em->getConnection()->fetchOne(
                'SELECT 1 FROM '.MAUTIC_TABLE_PREFIX.'lead_lists_leads WHERE lead_id = ? AND leadlist_id = ? AND manually_removed = 0',
                [$lead->getId(), $segmentId]
            );
        }
        $dnc   = $this->dncModel->isContactable($lead, 'email');
        $added = $lead->getDateAdded();

        return new ContactSnapshot(
            id: (int) $lead->getId(),
            fields: array_change_key_case($lead->getProfileFields()),
            tags: $tags,
            dncReason: is_int($dnc) ? $dnc : Planner::DNC_NONE,
            inSegment: $inSegment,
            dateAdded: $added instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($added) : null,
        );
    }

    private function apply(Plan $plan, ?Lead $lead, Subscriber $sub, ?int $segmentId, \Doctrine\DBAL\Connection $conn): void
    {
        if (null === $lead) {
            $lead = new Lead();
            $lead->setNewlyCreated(true);
            $plan->fields = ['email' => $sub->email] + $plan->fields;
        }
        if ([] !== $plan->fields) {
            // true: puste wartości w planie to celowe czyszczenie (np. lista grup)
            $this->leadModel->setFieldValues($lead, $plan->fields, true, false);
        }
        if ([] !== $plan->addTags || [] !== $plan->removeTags) {
            $this->leadModel->modifyTags($lead, $plan->addTags, $plan->removeTags ?: null, false);
        }
        if ($plan->create || [] !== $plan->fields || [] !== $plan->addTags || [] !== $plan->removeTags) {
            $this->leadModel->saveEntity($lead);
        }
        $id = (int) $lead->getId();

        if (null !== $plan->dateAdded) {
            $conn->executeStatement(
                'UPDATE '.MAUTIC_TABLE_PREFIX.'leads SET date_added = ? WHERE id = ? AND (date_added IS NULL OR date_added > ?)',
                [$plan->dateAdded->format('Y-m-d H:i:s'), $id, $plan->dateAdded->format('Y-m-d H:i:s')]
            );
        }
        if ($plan->addToSegment && null !== $segmentId) {
            $this->leadModel->addToLists($lead, [$segmentId]);
        }
        if (null !== $plan->dncReason) {
            $this->dncModel->addDncForContact($id, 'email', match ($plan->dncReason) {
                Planner::DNC_BOUNCED      => DNC::BOUNCED,
                Planner::DNC_MANUAL       => DNC::MANUAL,
                default                   => DNC::UNSUBSCRIBED,
            }, $plan->dncComment);
        }
    }

    private function tagSegment(string $tag, string $name, bool $dryRun, Report $report): void
    {
        $alias = substr($tag, 0, 190);
        $list  = $this->listModel->getRepository()->findOneBy(['alias' => $alias]);
        $tagEntity = $this->tagModel->getRepository()->findOneBy(['tag' => $tag]);
        if ($list instanceof LeadList && null !== $tagEntity) {
            return; // istnieje — nie nadpisujemy zmian zrobionych w panelu
        }
        $report->notes[] = ($dryRun ? 'Założyłbym' : 'Zakładam').' segment „'.$name.'” (tag '.$tag.')';
        if ($dryRun || null === $tagEntity) {
            return;
        }
        $list ??= new LeadList();
        $list->setName($name);
        $list->setAlias($alias);
        $list->setDescription('Kontakty z tagiem '.$tag.' (mautic:mailerlite:import).');
        $list->setIsPublished(true);
        $list->setIsGlobal(false);
        $list->setFilters([[
            'glue'       => 'and',
            'field'      => 'tags',
            'object'     => 'lead',
            'type'       => 'tags',
            'operator'   => 'in',
            'properties' => ['filter' => [(string) $tagEntity->getId()]],
        ]]);
        $this->listModel->saveEntity($list);
    }

    private function summary(SymfonyStyle $io, Report $r, bool $dryRun, ?ApiSource $api, float $secs, mixed $csv): void
    {
        ksort($r->counts);
        $io->section($dryRun ? 'Wynik (próbny — tak BYŁOBY)' : 'Wynik');
        $io->table(['Co', 'Ile'], array_map(null, array_keys($r->counts), $r->counts));

        foreach ($r->notes as $note) {
            $io->text('• '.$note);
        }
        if ([] !== $r->unmapped) {
            arsort($r->unmapped);
            $io->warning('Pola MailerLite bez odpowiednika (pominięte; --create-fields albo --map): '.implode(', ', array_map(static fn ($k, $v) => "$k ($v)", array_keys($r->unmapped), $r->unmapped)));
        }
        if ([] !== $r->invalid) {
            $io->warning(sprintf('Błędne adresy (%d): %s', count($r->invalid), implode(', ', array_slice($r->invalid, 0, 20))));
        }
        foreach (array_slice($r->errors, 0, 20) as $e) {
            $io->error($e);
        }
        if ($csv) {
            $io->text('Raport CSV: '.$csv);
        }
        $io->text(sprintf('Czas: %.1f s%s.', $secs, null !== $api ? ', zapytań do API: '.$api->requestCount() : ''));

        $this->logger->info('MailerLite import zakończony'.($dryRun ? ' (próbny)' : ''), $r->counts + ['errors' => count($r->errors), 'invalid' => count($r->invalid)]);
    }
}
