<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Thelia\Form;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\NotBlank;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Customer\Service\CustomerTitleService;
use Thelia\Domain\Localization\Service\CountryService;
use Thelia\Model\AddressQuery;
use Thelia\Model\Lang;
use Thelia\Model\StateQuery;
use Thelia\Model\Tools\ModelCriteriaTools;

/**
 * Class AddressCreateForm.
 *
 * @author Manuel Raynaud <manu@raynaud.io>
 */
class AddressCreateForm extends FirewallForm
{
    use AddressCountryValidationTrait;
    use AddressLegalIdentifiersValidationTrait;

    public function __construct(
        protected CountryService $countryService,
        protected CustomerTitleService $customerTitleService,
    ) {
    }

    /**
     * in this function you add all the fields you need for your Form.
     * Form this you have to call add method on $this->formBuilder attribute :.
     *
     * $this->formBuilder->add("name", TextType::class)
     *   ->add("email", EmailType::class, array(
     *           "attr" => array(
     *               "class" => "field"
     *           ),
     *           "label" => "email",
     *           "constraints" => array(
     *               new \Symfony\Component\Validator\Constraints\NotBlank()
     *           )
     *       )
     *   )
     *   ->add('age', IntegerType::class);
     */
    protected function buildForm(): void
    {
        $data = $this->formBuilder->getData();
        $customerId = $this->getRequest()->getSession()->getCustomerUser()?->getId();
        $addressCount = $customerId !== null ? AddressQuery::create()->findByCustomerId($customerId)->count() : 0;
        $labelData = $data['label'] ?? Translator::getInstance()->trans('Main address');

        if ($addressCount > 1 && !isset($data['label'])) {
            $labelData = Translator::getInstance()->trans('Address #%', ['%' => $addressCount + 1]);
        }

        $this->formBuilder
            ->add('label', TextType::class, [
                'constraints' => [
                    new NotBlank(),
                ],
                'label' => Translator::getInstance()->trans('Address label'),
                'label_attr' => [
                    'for' => 'address_label',
                ],
                'data' => $labelData,
            ])
            ->add('title', ChoiceType::class, [
                'constraints' => [
                    new NotBlank(),
                ],
                'choices' => $this->customerTitleService->getTitleAsFormChoices(),
                'label' => Translator::getInstance()->trans('Customer title'),
                'expanded' => false,
                'multiple' => false,
                'label_attr' => [
                    'for' => 'title',
                ],
            ])
            ->add('firstname', TextType::class, [
                'constraints' => [
                    new NotBlank(),
                ],
                'label' => Translator::getInstance()->trans('First Name'),
                'label_attr' => [
                    'for' => 'firstname',
                ],
            ])
            ->add('lastname', TextType::class, [
                'constraints' => [
                    new NotBlank(),
                ],
                'label' => Translator::getInstance()->trans('Last Name'),
                'label_attr' => [
                    'for' => 'lastname',
                ],
            ])
            ->add('company', TextType::class, [
                'label' => Translator::getInstance()->trans('Company Name'),
                'label_attr' => [
                    'for' => 'company',
                ],
                'required' => false,
            ])
            // Optional: an empty value is accepted. The Callback constraints only check the
            // format of a value that was typed, once `company` is filled.
            ->add('siret', TextType::class, [
                'constraints' => [
                    new Callback($this->verifySiret(...)),
                ],
                'label' => Translator::getInstance()->trans('Company registration number'),
                'label_attr' => [
                    'for' => 'siret',
                ],
                'required' => false,
            ])
            ->add('vat_number', TextType::class, [
                'constraints' => [
                    new Callback($this->verifyVatNumber(...)),
                ],
                'label' => Translator::getInstance()->trans('VAT number'),
                'label_attr' => [
                    'for' => 'vat_number',
                ],
                'required' => false,
            ])
            ->add('address1', TextType::class, [
                'constraints' => [
                    new NotBlank(),
                ],
                'label' => Translator::getInstance()->trans('Street Address'),
                'label_attr' => [
                    'for' => 'address1',
                ],
            ])
            ->add('address2', TextType::class, [
                'label' => Translator::getInstance()->trans('Address Line 2'),
                'label_attr' => [
                    'for' => 'address2',
                ],
                'required' => false,
            ])
            ->add('address3', TextType::class, [
                'label' => Translator::getInstance()->trans('Address Line 3'),
                'label_attr' => [
                    'for' => 'address3',
                ],
                'required' => false,
            ])
            ->add('city', TextType::class, [
                'constraints' => [
                    new NotBlank(),
                    new Callback(
                        $this->verifyCity(...),
                    ),
                ],
                'label' => Translator::getInstance()->trans('City'),
                'label_attr' => [
                    'for' => 'city',
                ],
            ])
            ->add('zipcode', TextType::class, [
                'constraints' => [
                    new NotBlank(),
                    new Callback(
                        $this->verifyZipCode(...),
                    ),
                ],
                'label' => Translator::getInstance()->trans('Zip code'),
                'label_attr' => [
                    'for' => 'zipcode',
                ],
            ])
            ->add('country', ChoiceType::class, [
                'constraints' => [
                    new NotBlank(),
                ],
                'choices' => $this->countryService->getAllCountriesChoiceType(),
                'label' => Translator::getInstance()->trans('Country'),
                'expanded' => false,
                'multiple' => false,
                'data' => $data['country'] ?? $this->countryService->getPreselectedCountry()->getId(),
                'label_attr' => [
                    'for' => 'country',
                ],
            ])
            ->add('state', ChoiceType::class, [
                'required' => false,
                'constraints' => [
                    new Callback(
                        $this->verifyState(...),
                    ),
                ],
                'choices' => $this->getStatesChoices($data['country'] ?? $this->countryService->getPreselectedCountry()->getId()),
                'label' => Translator::getInstance()->trans('State *'),
                'label_attr' => [
                    'for' => 'state',
                ],
                'placeholder' => Translator::getInstance()->trans('Select your state'),
            ])
            // Phone
            ->add('phone', TelType::class, [
                'label' => Translator::getInstance()->trans('Phone'),
                'label_attr' => [
                    'for' => 'phone',
                ],
                'required' => false,
            ])
            ->add('cellphone', TelType::class, [
                'label' => Translator::getInstance()->trans('Cellphone'),
                'label_attr' => [
                    'for' => 'cellphone',
                ],
                'required' => false,
            ]);
        // Default address

        $isDefaultAttr = [
            'label' => Translator::getInstance()->trans('Make this address as my primary address'),
            'label_attr' => [
                'for' => 'default_address',
            ],
            'required' => false,
        ];

        if ($addressCount === 0 || isset($data['isDefault'])) {
            $isDefaultAttr['disabled'] = true;
            $isDefaultAttr['data'] = true;
        }

        $this->formBuilder->add('is_default', CheckboxType::class, $isDefaultAttr);
    }

    /**
     * @return string the name of you form. This name must be unique
     */
    public static function getName(): string
    {
        return 'thelia_address_creation';
    }

    protected function getLocale()
    {
        $session = $this->request?->getSession();

        return $session?->getLang()->getLocale();
    }

    protected function getStatesChoices(?int $countryId): array
    {
        $states = StateQuery::create()
            ->filterByCountryId($countryId)
            ->filterByVisible(1);

        // The title of the language of the customer, else the one of the default language the shop
        // falls back on everywhere: a state nobody translated into the language of the session is
        // still offered, and not demanded of the customer while the list leaves it out.
        ModelCriteriaTools::getFrontEndI18n($states, $this->getLocale() ?? Lang::getDefaultLanguage()->getLocale(), ['TITLE'], null, 'ID');

        $states = $states
            ->orderBy('i18n_TITLE', Criteria::ASC)
            ->find();

        $statesChoices = [];

        foreach ($states as $state) {
            $statesChoices[$state->getVirtualColumn('i18n_TITLE')] = $state->getId();
        }

        return $statesChoices;
    }
}
