<?php

namespace App\Service\Seo;

use App\Entity\Producto;

/**
 * ItemList + Product/Offer JSON-LD para el Catálogo (SEO, nov 2026 — "otra
 * capa de SEO"): describe en datos estructurados los productos que de
 * verdad se ven en la página actual (precio, disponibilidad, imagen), para
 * que Google tenga base para mostrar resultados enriquecidos (precio,
 * "en existencia") en vez de solo título/descripción genéricos.
 *
 * Cada Offer usa como "url" la URL del Catálogo donde ese producto
 * aparece — no la del producto en sí, porque todavía no existen páginas
 * individuales por producto (ver "Otras capas futuras" en
 * docs/seo-notas.md). Es el mismo criterio que ya usa el sitemap de
 * imágenes: varias entidades compartiendo una sola URL mientras no haya
 * página propia por producto.
 *
 * Solo incluye productos con imagen Y precio real resuelto — ambos ya
 * deberían venir garantizados por ProductoRepository::buscarDisponibles(),
 * pero se revalida aquí para nunca publicar un Product/Offer a medias.
 * NUNCA incluye aggregateRating/review (no hay reseñas reales en el
 * sitio) — mismo criterio de "no inventar datos" que streetAddress en
 * SucursalDireccionHorario.
 */
final class ProductoJsonLd
{
    private const MONEDA = 'MXN';

    /**
     * @param Producto[] $productos
     */
    public function comoJson(array $productos, string $schemeAndHttpHost, string $catalogoUrl): ?string
    {
        $items = [];
        foreach ($productos as $producto) {
            $imagen = $producto->getImagen();
            $precio = $producto->getPrecioDesde();
            if ($imagen === null || $precio === null) {
                continue;
            }

            $items[] = [
                '@type' => 'ListItem',
                'position' => count($items) + 1,
                'item' => [
                    '@type' => 'Product',
                    'name' => $producto->getNombre(),
                    'description' => $producto->getDescripcion() !== '' ? $producto->getDescripcion() : $producto->getNombre(),
                    'image' => $schemeAndHttpHost.$imagen->getPath(),
                    'sku' => $producto->getSlug(),
                    'offers' => [
                        '@type' => 'Offer',
                        'url' => $catalogoUrl,
                        'priceCurrency' => self::MONEDA,
                        'price' => number_format($precio, 2, '.', ''),
                        'availability' => $producto->getStockTotal() > 0
                            ? 'https://schema.org/InStock'
                            : 'https://schema.org/OutOfStock',
                    ],
                ],
            ];
        }

        if ($items === []) {
            return null;
        }

        $documento = [
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'itemListElement' => $items,
        ];

        return json_encode($documento, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null;
    }
}
