<?php

namespace App\Console\Commands;

use AmoCRM\Client\AmoCRMApiClient;
use AmoCRM\Client\LongLivedAccessToken;
use AmoCRM\Collections\ContactsCollection;
use AmoCRM\Collections\CustomFields\CustomFieldEnumsCollection;
use AmoCRM\Collections\CustomFields\CustomFieldsCollection;
use AmoCRM\Collections\CustomFieldsValuesCollection;
use AmoCRM\Collections\Leads\LeadsCollection;
use AmoCRM\Exceptions\AmoCRMApiException;
use AmoCRM\Helpers\EntityTypesInterface;
use AmoCRM\Models\CompanyModel;
use AmoCRM\Models\ContactModel;
use AmoCRM\Models\CustomFields\EnumModel;
use AmoCRM\Models\CustomFields\MultiselectCustomFieldModel;
use AmoCRM\Models\CustomFieldsValues\MultiselectCustomFieldValuesModel;
use AmoCRM\Models\CustomFieldsValues\ValueCollections\MultiselectCustomFieldValueCollection;
use AmoCRM\Models\CustomFieldsValues\ValueModels\MultiselectCustomFieldValueModel;
use AmoCRM\Models\LeadModel;
use Illuminate\Console\Command;

class AmoCrmPopulate extends Command
{
    protected $signature = 'amocrm:populate';

    protected $description = 'Creates 1000 leads/contacts/companies, adds multiselect field, updates leads';

    private const BATCH_SIZE = 10;

    private const TOTAL = 1000;

    private const FIELD_CODE = 'TEST_MULTISELECT_CF';

    private AmoCRMApiClient $apiClient;

    public function handle(): int
    {
        $this->setupClient();

        $this->info('Step 1: Creating '.self::TOTAL.' leads, contacts, companies...');
        $leadIds = $this->createEntities();
        $this->info('Created '.count($leadIds).' leads.');

        $this->info('Step 2: Creating multiselect custom field...');
        $field = $this->createMultiselectField();
        $this->info("Created field \"{$field->getName()}\" (ID: {$field->getId()}).");

        $this->info('Step 3: Updating all leads with random multiselect values...');
        $enums = iterator_to_array($field->getEnums());
        $this->updateLeads($leadIds, $field->getId(), $enums);
        $this->info('All leads updated successfully.');

        return self::SUCCESS;
    }

    private function setupClient(): void
    {
        $token = config('services.amocrm.long_lived_token');
        $domain = config('services.amocrm.base_domain');

        $this->apiClient = new AmoCRMApiClient;
        $this->apiClient
            ->setAccessToken(new LongLivedAccessToken($token))
            ->setAccountBaseDomain($domain);
    }

    /**
     * Создаёт сделки, каждая с одним контактом и одной компанией, батчами.
     *
     * @return int[]
     */
    private function createEntities(): array
    {
        $leadIds = [];
        $batches = array_chunk(range(1, self::TOTAL), self::BATCH_SIZE);
        $total = count($batches);

        foreach ($batches as $i => $batch) {
            $collection = new LeadsCollection;

            foreach ($batch as $n) {
                $collection->add(
                    (new LeadModel)
                        ->setName("Lead #{$n}")
                        ->setPrice(random_int(1000, 100000))
                        ->setRequestId("lead-{$n}")
                        ->setContacts(
                            (new ContactsCollection)->add(
                                (new ContactModel)
                                    ->setFirstName('Contact')
                                    ->setLastName("#{$n}")
                            )
                        )
                        ->setCompany(
                            (new CompanyModel)->setName("Company #{$n}")
                        )
                );
            }

            try {
                $added = $this->apiClient->leads()->addComplex($collection);
            } catch (AmoCRMApiException $e) {
                $this->error('Batch '.($i + 1).' failed: '.$e->getMessage());
                throw $e;
            }

            foreach ($added as $lead) {
                $leadIds[] = $lead->getId();
            }

            $this->line(sprintf('  Batch %d/%d done (%d leads total)', $i + 1, $total, count($leadIds)));
        }

        return $leadIds;
    }

    /**
     * Возвращает существующее поле мультисписка по коду или создаёт его, если не найдено.
     */
    private function createMultiselectField(): MultiselectCustomFieldModel
    {
        $service = $this->apiClient->customFields(EntityTypesInterface::LEADS);

        $existing = $service->get()->getBy('code', self::FIELD_CODE);
        if ($existing !== null) {
            $this->line('  Field already exists, reusing it.');

            /** @var MultiselectCustomFieldModel $existing */
            return $existing;
        }

        $field = (new MultiselectCustomFieldModel)
            ->setName('Test Multiselect')
            ->setCode(self::FIELD_CODE)
            ->setSort(100)
            ->setEnums(
                (new CustomFieldEnumsCollection)
                    ->add((new EnumModel)->setValue('Option A')->setSort(10))
                    ->add((new EnumModel)->setValue('Option B')->setSort(20))
                    ->add((new EnumModel)->setValue('Option C')->setSort(30))
            );

        try {
            $result = $service->add((new CustomFieldsCollection)->add($field));
        } catch (AmoCRMApiException $e) {
            $this->error('Custom field creation failed: '.$e->getMessage());
            throw $e;
        }

        /** @var MultiselectCustomFieldModel $created */
        $created = $result->first();

        return $created;
    }

    /**
     * Обновляет все сделки, устанавливая случайный набор значений мультисписка, батчами.
     *
     * @param  int[]  $leadIds
     * @param  EnumModel[]  $enums
     */
    private function updateLeads(array $leadIds, int $fieldId, array $enums): void
    {
        $batches = array_chunk($leadIds, self::BATCH_SIZE);
        $total = count($batches);

        foreach ($batches as $i => $batch) {
            $collection = new LeadsCollection;

            foreach ($batch as $leadId) {
                $randomEnums = $this->randomSubset($enums);

                $valueCollection = new MultiselectCustomFieldValueCollection;
                foreach ($randomEnums as $enum) {
                    $valueCollection->add(
                        (new MultiselectCustomFieldValueModel)->setEnumId($enum->getId())
                    );
                }

                $collection->add(
                    (new LeadModel)
                        ->setId($leadId)
                        ->setCustomFieldsValues(
                            (new CustomFieldsValuesCollection)->add(
                                (new MultiselectCustomFieldValuesModel)
                                    ->setFieldId($fieldId)
                                    ->setValues($valueCollection)
                            )
                        )
                );
            }

            try {
                $this->apiClient->leads()->update($collection);
            } catch (AmoCRMApiException $e) {
                $this->error('Update batch '.($i + 1).' failed: '.$e->getMessage());
                throw $e;
            }

            $this->line(sprintf('  Update batch %d/%d done', $i + 1, $total));
        }
    }

    /**
     * Возвращает случайный непустой subset из переданного массива.
     *
     * @param  EnumModel[]  $items
     * @return EnumModel[]
     */
    private function randomSubset(array $items): array
    {
        $keys = array_rand($items, random_int(1, count($items)));

        return array_map(fn ($k) => $items[$k], (array) $keys);
    }
}
