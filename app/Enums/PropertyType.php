<?php

namespace App\Enums;

enum PropertyType: string
{
    case Apartment = 'apartment';
    case Building = 'building';
    case Flats = 'flats';
    case Villa = 'villa';
    case Shop = 'shop';
    case Store = 'store';
    case Office = 'office';
    case Bedspace = 'bedspace';
    case LaborCamp = 'labor_camp';
    case Warehouse = 'warehouse';
    case Workshop = 'workshop';
    case Land = 'land';
    case Garage = 'garage';
}
