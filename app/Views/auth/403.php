<div class="d-flex flex-column align-items-center text-center py-5">
  <div class="display-1 fw-bold" style="color:var(--accent)"><i class="bi bi-shield-lock"></i></div>
  <h2 class="fw-bold mt-2">Esta sección no está disponible para tu rol</h2>
  <p class="text-body-secondary mb-4">Necesitas el rol <span class="atl-rol <?= e($nivel) ?>"><?= e(App\Core\Auth::ROLES[$nivel][0]) ?></span> o superior. Si lo necesitas, pídeselo a un administrador.</p>
  <a class="btn btn-primary" href="/"><i class="bi bi-house-door me-1"></i> Volver al tablero</a>
</div>
