<?php
declare(strict_types=1);

namespace Utsav\StoleCrossSell\Console\Command;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Utsav\StoleCrossSell\Model\CrossSellWriter;

/**
 * bin/magento utsav:crosssell:import <file.csv> [--dry-run]
 *
 * CSV columns: sku, crosssell_skus (comma separated). Other columns are ignored.
 * Each cross-sell SKU is APPENDED to the product's existing cross-sells, in the order given.
 * Links that already exist are left alone, so the same file can be imported again safely.
 */
class ImportCommand extends Command
{
    private CrossSellWriter $writer;
    private ResourceConnection $resource;
    private MetadataPool $metadataPool;

    public function __construct(CrossSellWriter $writer, ResourceConnection $resource, MetadataPool $metadataPool)
    {
        $this->writer = $writer;
        $this->resource = $resource;
        $this->metadataPool = $metadataPool;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('utsav:crosssell:import')
            ->setDescription('Append cross-sell SKUs from a CSV (sku, crosssell_skus) to existing cross-sells')
            ->addArgument('file', InputArgument::REQUIRED, 'CSV file path')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check the file, change nothing');
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = (string)$input->getArgument('file');
        $dryRun = (bool)$input->getOption('dry-run');
        $fh = is_readable($file) ? fopen($file, 'r') : false;
        if (!$fh) {
            $output->writeln('<error>Cannot read ' . $file . '</error>');
            return Command::FAILURE;
        }
        $header = array_map(fn($h) => strtolower(trim((string)$h, " \t\n\r\0\x0B\xEF\xBB\xBF")), (array)fgetcsv($fh));
        $skuCol = array_search('sku', $header, true);
        $csCol = array_search('crosssell_skus', $header, true);
        if ($skuCol === false || $csCol === false) {
            $output->writeln('<error>CSV needs the columns sku and crosssell_skus. Found: ' . implode(', ', $header) . '</error>');
            return Command::FAILURE;
        }

        $rows = [];
        $allSkus = [];
        while (($row = fgetcsv($fh)) !== false) {
            $sku = trim((string)($row[$skuCol] ?? ''));
            $links = array_values(array_filter(array_map('trim', explode(',', (string)($row[$csCol] ?? '')))));
            if ($sku === '' || !$links) {
                continue;
            }
            $rows[] = [$sku, $links];
            $allSkus[$sku] = true;
            foreach ($links as $l) {
                $allSkus[$l] = true;
            }
        }
        fclose($fh);

        $ids = [];       // sku => entity_id
        $linkIds = [];   // sku => link field value (entity_id; row_id on Adobe Commerce)
        $linkField = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
        $conn = $this->resource->getConnection();
        foreach (array_chunk(array_keys($allSkus), 1000) as $chunk) {
            $select = $conn->select()
                ->from($this->resource->getTableName('catalog_product_entity'), ['sku', 'entity_id', $linkField])
                ->where('sku IN (?)', $chunk);
            foreach ($conn->fetchAll($select) as $r) {
                $ids[$r['sku']] = (int)$r['entity_id'];
                $linkIds[$r['sku']] = (int)$r[$linkField];
            }
        }

        $counts = ['added' => 0, 'exists' => 0, 'missing product sku' => 0, 'missing cross-sell sku' => 0];
        foreach ($rows as [$sku, $links]) {
            if (!isset($linkIds[$sku])) {
                $counts['missing product sku']++;
                $output->writeln("<comment>Not found: $sku</comment>");
                continue;
            }
            foreach ($links as $l) {
                if (!isset($ids[$l])) {
                    $counts['missing cross-sell sku']++;
                    $output->writeln("<comment>Not found: $l (cross-sell of $sku)</comment>");
                    continue;
                }
                $status = $dryRun ? 'added' : $this->writer->append($linkIds[$sku], $ids[$l]);
                $counts[$status]++;
            }
        }

        $output->writeln($dryRun ? '<info>Dry run, nothing changed. Would be:</info>' : '<info>Done</info>');
        $output->writeln(sprintf('  products in file           %d', count($rows)));
        foreach ($counts as $k => $n) {
            $output->writeln(sprintf('  %-26s %d', $k, $n));
        }
        if (!$dryRun) {
            $output->writeln('Now run: bin/magento cache:clean full_page block_html');
        }
        return Command::SUCCESS;
    }
}
