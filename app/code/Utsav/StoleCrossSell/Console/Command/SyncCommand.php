<?php
declare(strict_types=1);

namespace Utsav\StoleCrossSell\Console\Command;

use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Utsav\StoleCrossSell\Model\Rules;
use Utsav\StoleCrossSell\Model\Sync;

/**
 * bin/magento utsav:stole-fbt:sync --csv=var/export/stole_fbt_crosssell.csv   (CSV for Import, DB untouched)
 * bin/magento utsav:stole-fbt:sync [--sku=SKU ...] [--dry-run] [--remove]   (write links directly)
 *
 * Appends the color-matched stole to the cross-sells (FBT) of every eligible product.
 * Existing cross-sells are kept. Safe to run again: a stole already there is left alone.
 *
 * --csv writes a Magento product import file (sku, crosssell_skus, crosssell_position) where
 * crosssell_skus = the product's existing cross-sells in their current order + the stole at the end.
 * Import it with System > Data Transfer > Import, entity Products, behavior Add/Update.
 */
class SyncCommand extends Command
{
    private const PAGE_SIZE = 500;

    private Sync $sync;
    private CollectionFactory $collectionFactory;
    private State $appState;

    public function __construct(Sync $sync, CollectionFactory $collectionFactory, State $appState)
    {
        $this->sync = $sync;
        $this->collectionFactory = $collectionFactory;
        $this->appState = $appState;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('utsav:stole-fbt:sync')
            ->setDescription('Append the color-matched stole to product cross-sells (FBT section)')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these SKUs')
            ->addOption('csv', null, InputOption::VALUE_REQUIRED,
                'Write an import CSV to this path instead of changing the database')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be added, change nothing')
            ->addOption('remove', null, InputOption::VALUE_NONE, 'Undo: remove the rule\'s stole from these products');
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->appState->setAreaCode(Area::AREA_ADMINHTML);
        } catch (LocalizedException $e) {
            // area already set
        }
        $csvPath = trim((string)$input->getOption('csv'));
        $mode = $input->getOption('remove') ? 'remove' : ($input->getOption('dry-run') ? 'dry-run' : 'append');
        $csv = null;
        if ($csvPath !== '') {
            $mode = 'csv';
            $csv = @fopen($csvPath, 'w');
            if (!$csv) {
                $output->writeln('<error>Cannot write ' . $csvPath . '</error>');
                return Command::FAILURE;
            }
            fputcsv($csv, ['sku', 'crosssell_skus', 'crosssell_position']);
        }
        $skus = array_filter(array_map('trim', (array)$input->getOption('sku')));
        $verbose = $output->isVerbose() || $skus || $mode === 'dry-run';

        $missing = array_diff((new Rules())->getStoleSkus(), array_keys($this->sync->getStoleIds()));
        if ($missing) {
            $output->writeln('<comment>Stole SKUs not found in the catalog (their products are skipped): '
                . implode(', ', $missing) . '</comment>');
        }
        $output->writeln(sprintf('Mode: %s | color attribute: %s', $mode, $this->sync->getColorAttribute()));

        $counts = [];
        $perStole = [];
        $colorsToDefault = [];
        $page = 1;
        do {
            $collection = $this->collectionFactory->create();
            $collection->addAttributeToSelect([$this->sync->getColorAttribute(), 'visibility'])
                ->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE])
                ->setOrder('entity_id', 'ASC')
                ->setPageSize(self::PAGE_SIZE)
                ->setCurPage($page);
            if ($skus) {
                $collection->addAttributeToFilter('sku', ['in' => $skus]);
            }
            $lastPage = $collection->getLastPageNumber();
            $collection->load()->addCategoryIds();
            $existing = [];
            if ($csv) {
                $ids = [];
                foreach ($collection as $product) {
                    $ids[] = $this->sync->getProductLinkId($product);
                }
                $existing = $this->sync->getCrossSellSkus($ids);
            }

            foreach ($collection as $product) {
                $r = $this->sync->process($product, $csv ? 'dry-run' : $mode);
                if ($csv && $r['status'] === 'would-add') {
                    $current = $existing[$this->sync->getProductLinkId($product)] ?? [];
                    if (in_array($r['stole'], $current, true)) {
                        $r['status'] = 'exists';
                    } else {
                        $all = array_merge($current, [$r['stole']]);
                        fputcsv($csv, [$product->getSku(), implode(',', $all), implode(',', range(1, count($all)))]);
                        $r['status'] = 'csv-row';
                    }
                }
                $counts[$r['status']] = ($counts[$r['status']] ?? 0) + 1;
                if ($r['stole'] !== '' && strpos($r['status'], 'skip') !== 0) {
                    $perStole[$r['stole']] = ($perStole[$r['stole']] ?? 0) + 1;
                    if ($r['stole'] === Rules::DEFAULT_STOLE && strcasecmp($r['color'], 'Multi') !== 0) {
                        $colorsToDefault[$r['color'] ?: '(blank)'] = true;
                    }
                }
                if ($verbose) {
                    $output->writeln(sprintf('%-20s %-12s %-10s %s', $product->getSku(), $r['color'] ?: '-',
                        $r['stole'] ?: '-', $r['status']));
                }
            }
            $page++;
        } while ($page <= $lastPage);

        if ($csv) {
            fclose($csv);
            $output->writeln('<info>CSV written: ' . $csvPath . '</info> (' . ($counts['csv-row'] ?? 0) . ' products)');
            $output->writeln('Import: System > Data Transfer > Import, Entity Type Products, Import Behavior Add/Update');
        }
        ksort($counts);
        ksort($perStole);
        $output->writeln('');
        $output->writeln('<info>Result</info>');
        foreach ($counts as $status => $n) {
            $output->writeln(sprintf('  %-28s %d', $status, $n));
        }
        if ($perStole) {
            $output->writeln('<info>Products per stole</info>');
            foreach ($perStole as $stole => $n) {
                $output->writeln(sprintf('  %-28s %d', $stole, $n));
            }
        }
        if ($colorsToDefault) {
            $output->writeln('<comment>Colors not in the table, given ' . Rules::DEFAULT_STOLE . ': '
                . implode(', ', array_keys($colorsToDefault)) . '</comment>');
        }
        if ($mode === 'append' || $mode === 'remove') {
            $output->writeln('Now run: bin/magento cache:clean full_page block_html');
        }
        return Command::SUCCESS;
    }
}
