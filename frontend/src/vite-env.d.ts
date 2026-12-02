/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_API_BASE_URL?: string
  /** `demo` liga a sessão demonstrativa local; só tem efeito em `npm run dev`. */
  readonly VITE_AUTH_MODE?: string
  /** JSON com contas de teste para a troca rápida de perfil; só tem efeito em `npm run dev`. */
  readonly VITE_DEMO_ACCOUNTS?: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
