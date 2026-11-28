<?php

namespace App\Controller\Admin;

use App\Entity\ProductoImagen;
use App\Repository\ProductoRepository;
use App\Service\Catalog\ProductImageResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Panel interno (protegido por HTTP Basic, ver config/packages/security.yaml)
 * para subir manualmente la foto de cada producto del catálogo. La lista de
 * productos viene de la base de datos (ver App\Service\Catalog\CatalogImportService),
 * no de Google Sheets directamente.
 */
#[Route('/admin/imagenes')]
final class ImageUploadController extends AbstractController
{
    public function __construct(
        private readonly ProductoRepository $productoRepository,
        private readonly ProductImageResolver $imageResolver,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'admin_images_index', methods: ['GET'])]
    public function index(): Response
    {
        $productos = $this->productoRepository->findAllConRelaciones();

        // Los que no tienen imagen primero, para priorizar el trabajo
        // pendiente. Entre esos, de mayor a menor según orden de inserción
        // (pedido explícito del usuario, nov 2026) — se usa el id
        // autoincremental, NO creadoEn: creado_en es DATETIME (precisión de
        // un segundo) y el sync suele crear varios productos en la misma
        // corrida, así que muchos quedan con el mismo segundo exacto;
        // usort es estable, así que esos "empates" caían de vuelta al orden
        // alfabético original y parecía que no se habían reordenado. El id
        // nunca empata — crece siempre en el mismo orden en que se
        // insertaron las filas, con o sin el mismo segundo. Los que ya
        // tienen imagen se quedan en su orden original (alfabético, de
        // findAllConRelaciones()).
        usort($productos, static function ($a, $b): int {
            $aSinImagen = $a->getImagen() === null;
            $bSinImagen = $b->getImagen() === null;

            if ($aSinImagen !== $bSinImagen) {
                return $aSinImagen ? -1 : 1;
            }

            if ($aSinImagen) {
                return $b->getId() <=> $a->getId();
            }

            return 0;
        });

        return $this->render('admin/images/index.html.twig', [
            'productos' => $productos,
        ]);
    }

    #[Route('/subir/{slug}', name: 'admin_images_upload', methods: ['POST'])]
    public function upload(string $slug, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('upload-image-'.$slug, (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido, intenta de nuevo.');

            return $this->redirectToRoute('admin_images_index');
        }

        $producto = $this->productoRepository->findOneBySlug($slug);
        if ($producto === null) {
            $this->addFlash('error', 'Producto no encontrado (¿ya corriste app:catalog:sync?).');

            return $this->redirectToRoute('admin_images_index');
        }

        $file = $request->files->get('imagen');
        if (!$file) {
            $this->addFlash('error', 'No se recibió ninguna imagen.');

            return $this->redirectToRoute('admin_images_index');
        }

        try {
            // OJO: leer mimeType/size ANTES de store(), porque store() mueve el
            // archivo físicamente (UploadedFile::move()) y después de eso el
            // objeto $file ya no puede leer su tmp original (por eso tronaba
            // con "file does not exist or is not readable").
            $mimeType = (string) $file->getMimeType();
            $tamanio = (int) $file->getSize();
            $path = $this->imageResolver->store($slug, $file);

            $imagen = $producto->getImagen();
            if ($imagen === null) {
                $imagen = new ProductoImagen($producto, $path, $mimeType, $tamanio);
                $this->em->persist($imagen);
                $producto->setImagen($imagen);
            } else {
                $imagen->actualizar($path, $mimeType, $tamanio);
            }

            $this->em->flush();

            $this->addFlash('success', sprintf('Imagen actualizada para "%s".', $producto->getNombre()));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('admin_images_index');
    }
}
