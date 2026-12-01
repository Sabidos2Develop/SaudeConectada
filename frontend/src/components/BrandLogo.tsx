import brandIcon from '../../assets/icone-saude-conectada.svg'
import ecgLine from '../../assets/logo-linha-ecg.svg'

/**
 * Proporção em relação ao componente "Marca / Logo" do Figma (170 × 50 px).
 * `sm` é o tamanho do componente, usado no cabeçalho; `md` é o das telas de acesso (ícone de 64 px).
 */
const SCALES = { sm: 1, md: 64 / 44 } as const

/**
 * Logo horizontal da marca: ícone, "SAÚDE", linha de batimento cardíaco e "CONECTADA".
 * As medidas abaixo são as do componente no Figma, multiplicadas pela escala.
 */
export function BrandLogo({ size = 'md', className = '' }: { size?: keyof typeof SCALES; className?: string }) {
  const px = (value: number) => `${value * SCALES[size]}px`

  return (
    <div role="img" aria-label="Saúde Conectada" className={`flex shrink-0 items-center ${className}`} style={{ gap: px(10) }}>
      <img
        src={brandIcon}
        alt=""
        style={{ width: px(44), height: px(44), borderRadius: px(12), boxShadow: `0 ${px(6)} ${px(16)} rgb(43 209 191 / 0.35)` }}
      />
      <div
        aria-hidden="true"
        className="relative font-bold text-sc-primary"
        style={{ width: px(116), height: px(50), fontSize: px(16), lineHeight: px(24) }}
      >
        <span className="absolute left-0" style={{ top: px(1) }}>
          SAÚDE
        </span>
        {/* O vetor fica em (1, 17) com 115 × 15; o arquivo inclui 0,5 px de traço em cada lado. */}
        <img src={ecgLine} alt="" className="absolute max-w-none" style={{ left: px(0.5), top: px(16.5), width: px(116), height: px(16) }} />
        <span className="absolute left-0" style={{ top: px(25) }}>
          CONECTADA
        </span>
      </div>
    </div>
  )
}
