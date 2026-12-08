<?php

declare(strict_types=1);

namespace NVision\AmastyQuoteApi\Model\Quote;

use NVision\AmastyQuoteApi\Api\Data\QuoteInterface;
use Amasty\RequestQuote\Api\QuoteRepositoryInterface;
use Amasty\RequestQuote\Model\ConfigProvider;
use Amasty\RequestQuote\Model\Quote\Action\MoveInCart;
use Amasty\RequestQuote\Model\Quote\Action\MoveInQuote;
use Amasty\RequestQuote\Model\QuoteFactory;
use Amasty\RequestQuote\Model\Quote\CustomerAccount\QuoteRepository as CustomerQuoteRepository;
use NVision\AmastyQuoteApi\Model\Quote;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\Validator\EmailAddress as EmailAddressValidator;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Psr\Log\LoggerInterface;

class QuoteManagement extends \Amasty\RequestQuote\Model\Quote\QuoteManagement implements \NVision\AmastyQuoteApi\Api\QuoteManagementInterface
{
    /**
     * @var ConfigProvider
     */
    private $configProvider;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var QuoteRepositoryInterface
     */
    private $quoteRepository;
    /**
     * @var CustomerRepositoryInterface
     */
    private $customerRepository;

    /**
     * @var CustomerRegistry
     */
    private $customerRegistry;

    /**
     * @var QuoteFactory
     */
    private $quoteFactory;

    /**
     * @var MoveInCart
     */
    private $moveInCart;

    /**
     * @var MoveInQuote
     */
    private $moveInQuote;

    /**
     * @var EmailAddressValidator
     */
    private $emailAddressValidator;

    /**
     * @var Request
     */
    private $request;

    /**
     * @var ProductRepositoryInterface
     */
    private $productRepository;

    /**
     * @var CustomerQuoteRepository
     */
    private $customerQuoteRepository;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        ConfigProvider              $configProvider,
        StoreManagerInterface       $storeManager,
        QuoteRepositoryInterface    $quoteRepository,
        CustomerRepositoryInterface $customerRepository,
        CustomerRegistry            $customerRegistry,
        QuoteFactory                $quoteFactory,
        MoveInCart                  $moveInCart,
        MoveInQuote                 $moveInQuote,
        EmailAddressValidator       $emailAddressValidator,
        Request                     $request,
        ProductRepositoryInterface  $productRepository,
        CustomerQuoteRepository     $customerQuoteRepository,
        LoggerInterface             $logger,
    )
    {
        $this->configProvider = $configProvider;
        $this->storeManager = $storeManager;
        $this->quoteRepository = $quoteRepository;
        $this->customerRepository = $customerRepository;
        $this->customerRegistry = $customerRegistry;
        $this->quoteFactory = $quoteFactory;
        $this->moveInCart = $moveInCart;
        $this->moveInQuote = $moveInQuote;
        $this->emailAddressValidator = $emailAddressValidator;
        $this->request = $request;
        $this->productRepository = $productRepository;
        $this->customerQuoteRepository = $customerQuoteRepository;
        $this->logger = $logger;

        Parent::__construct($configProvider, $storeManager, $quoteRepository, $customerRepository, $customerRegistry,
            $quoteFactory, $moveInCart, $moveInQuote, $emailAddressValidator);
    }


    public function updateQuote(): QuoteInterface|bool
    {
        $quoteData = $this->request->getBodyParams();

        if ($quoteData) {
            try {
                $quote = $this->quoteRepository->get($quoteData['id']);
            } catch (\Exception $e) {
                throw new NotFoundException(__("The quote requested can't be found."));
            }

            try {
                $quote->setStatus((int)$quoteData['status']);
                $quote->setCustomerNote($quoteData['quote_customer_note']);

                if (!empty($quoteData['items'])) {
                    $requestItems = $quoteData['items'];
                    $matchedKeys = [];

                    //Check existing quoteItems and update them
                    foreach ($quote->getAllItems() as $item) {
                        $key = $this->findRequestItemKey(
                            $requestItems,
                            (int)$item->getId(),
                            (string)$item->getExternalId(),
                            $matchedKeys
                        );

                        if ($key !== null) {
                            $itemData = $requestItems[$key];
                            $item->setQty((int)$itemData['qty']);
                            if (array_key_exists('price', $itemData) && $itemData['price'] !== '') {
                                $item->setCustomPrice((float)$itemData['price']);
                                $item->setOriginalCustomPrice((float)$itemData['price']);
                                $item->getProduct()->setIsSuperMode(true);
                            }
                            if (array_key_exists('external_id', $itemData) && $itemData['external_id'] !== '') {
                                $item->setExternalId($itemData['external_id']);
                            }
                            $matchedKeys[$key] = true;
                        } else {
                            $item->delete(); //Item is found in quote but not in the request, so delete the item.
                        }
                    }
                    //Request items that did not match an existing quote item are added as new items.
                    $this->addProductsToQuote($quote, array_diff_key($requestItems, $matchedKeys));
                }

                $this->quoteRepository->save($quote);
                $amastyQuote = $this->customerQuoteRepository->get((int)$quote->getId());
                return new Quote($amastyQuote);
            } catch (LocalizedException $e) {
                throw $e;
            } catch (\Exception $e) {
                $this->logger->critical($e);
                throw new CouldNotSaveException(__("The quote can't be updated."), $e);
            }
        }
        return false;
    }

    public function createQuote(): QuoteInterface|bool
    {
        $quoteData = $this->request->getBodyParams();

        if ($quoteData) {
            $quote = $this->createCustomerQuoteCart((int)$quoteData['customer_id'], (int)$quoteData['store_id'], (int)$quoteData['status'], $quoteData);

            if (!empty($quoteData['items'])) {
                $this->addProductsToQuote($quote, $quoteData['items']);
            }

            try {
                $this->quoteRepository->save($quote);
                $amastyQuote = $this->customerQuoteRepository->get((int)$quote->getId());
                return new Quote($amastyQuote);
            } catch (LocalizedException $e) {
                throw $e;
            } catch (\Exception $e) {
                $this->logger->critical($e);
                throw new CouldNotSaveException(__("The quote can't be created."), $e);
            }
        }
        return false;
    }

    /**
     * Returns the key of the request item that belongs to the given quote item, or null if none matches.
     * A request item matches on its 'id' or 'item_id' (the quote item id), or else on 'external_id'
     * when the quote item already has that external id. Request items in $matchedKeys are skipped.
     */
    private function findRequestItemKey(
        array $requestItems,
        int $quoteItemId,
        string $externalId,
        array $matchedKeys
    ): int|string|null {
        foreach ($requestItems as $key => $itemData) {
            if (isset($matchedKeys[$key])) {
                continue;
            }
            $requestItemId = $itemData['id'] ?? $itemData['item_id'] ?? null;
            if ($requestItemId !== null && $requestItemId !== '' && (int)$requestItemId === $quoteItemId) {
                return $key;
            }
        }

        if ($externalId !== '') {
            foreach ($requestItems as $key => $itemData) {
                if (!isset($matchedKeys[$key])
                    && isset($itemData['external_id'])
                    && (string)$itemData['external_id'] === $externalId
                ) {
                    return $key;
                }
            }
        }
        return null;
    }

    /**
     * @throws NoSuchEntityException
     * @throws InputException
     * @throws LocalizedException
     */
    private function addProductsToQuote($quote, $quoteItems): void
    {
        foreach ($quoteItems as $quoteItemData) {
            if (empty($quoteItemData['sku'])) {
                throw new InputException(__('Every new quote item needs a "sku".'));
            }
            $sku = (string)$quoteItemData['sku'];

            try {
                $product = $this->productRepository->get($sku);
            } catch (NoSuchEntityException $e) {
                throw new NoSuchEntityException(__('The product with SKU "%1" does not exist.', $sku), $e);
            }

            $quoteItem = $quote->addProduct($product, (int)$quoteItemData['qty']);
            if (is_string($quoteItem)) {
                // addProduct() returns an error message string instead of an item when the product can't be added.
                throw new LocalizedException(
                    __('The product with SKU "%1" can\'t be added to the quote: %2', $sku, $quoteItem)
                );
            }

            if (array_key_exists('price', $quoteItemData) && $quoteItemData['price'] !== '') {
                $quoteItem->setCustomPrice((float)$quoteItemData['price']);
                $quoteItem->setOriginalCustomPrice((float)$quoteItemData['price']);
                $quoteItem->getProduct()->setIsSuperMode(true);
            }
            if (array_key_exists('external_id', $quoteItemData) && $quoteItemData['external_id'] !== '') {
                $quoteItem->setExternalId($quoteItemData['external_id']);
            }
        }
    }

    private function createCustomerQuoteCart(int $customerId, int $storeId, int $newStatus, $additionalData = null): \Amasty\RequestQuote\Api\Data\QuoteInterface
    {
        $customer = $this->customerRepository->getById($customerId);
        $quote = $this->quoteFactory->create();
        $quote->setStoreId($storeId);
        $quote->setCustomer($customer);
        $quote->setCustomerIsGuest(0);
        $quote->setStatus($newStatus);
        $quote->setQuoteCurrencyCode($this->storeManager->getStore()->getBaseCurrencyCode());

        if ($additionalData['quote_customer_note']) {
            $quote->setCustomerNote($additionalData['quote_customer_note']);
        }
        return $quote;
    }
}
